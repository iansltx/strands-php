<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Storage\InMemoryStorage;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\VendedPlugins\ContextOffloader;
use Strands\VendedPlugins\InMemoryOffloadedContentStore;
use Strands\VendedPlugins\OffloadedContent;
use Strands\VendedPlugins\OffloadedContentStore;
use Strands\VendedPlugins\StorageOffloadedContentStore;

use function Amp\async;

final class UpstreamToolingOffloaderTest extends TestCase
{
    public function testSelectiveOffloadingReceivesToolNameAndTokenCount(): void
    {
        $calls = [];
        $offloader = new ContextOffloader(
            maxResultTokens: 2,
            previewTokens: 0,
            shouldOffload: static function (string $name, int $tokens) use (&$calls): bool {
                $calls[] = [$name, $tokens];
                return false;
            }
        );
        $result = new ToolResultBlock('id', 'success', [new TextBlock(str_repeat('large ', 100))]);

        self::assertSame($result, $offloader->maybeOffload($result, new ScriptedModel([]), 'keep'));
        self::assertSame('keep', $calls[0][0]);
        self::assertGreaterThan(2, $calls[0][1]);
    }

    public function testCallbackFailureFallsBackToSizeBasedOffloading(): void
    {
        $offloader = new ContextOffloader(
            maxResultTokens: 2,
            previewTokens: 0,
            shouldOffload: static function (): bool {
                throw new \RuntimeException('predicate unavailable');
            }
        );
        $result = new ToolResultBlock('id', 'success', [new TextBlock(str_repeat('large ', 100))]);

        self::assertNotSame($result, $offloader->maybeOffload($result, new ScriptedModel([]), 'fallback'));
    }

    public function testUnifiedStoragePreservesContentAndSupportsRemoval(): void
    {
        $storage = new InMemoryStorage();
        $store = new StorageOffloadedContentStore($storage);
        $content = [['text' => 'hello']];
        $reference = $store->put('success', $content);

        self::assertSame([$reference], $storage->list());
        self::assertSame($content, $store->get($reference)?->content);
        $store->remove($reference);
        self::assertNull($store->get($reference));
        $offloader = new ContextOffloader(store: $storage);
        self::assertSame('context_offloader', $offloader->name());
    }

    public function testMissingRetrievalReferenceReturnsToolError(): void
    {
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('unused')]),
            tools: (new ContextOffloader())->tools()
        ));

        $result = $agent->callToolResult('retrieve_offloaded_content', ['reference' => 'missing']);

        self::assertSame('error', $result->status);
        self::assertStringContainsString('Reference not found', $result->content[0]->toArray()['text']);
    }

    public function testRetrievalSearchesTextAndJsonByPatternAndLineRange(): void
    {
        $store = new InMemoryOffloadedContentStore();
        $text = new TextBlock("start\nwarning first\ncontext\nwarning second\nend");
        $json = new JsonBlock(['message' => 'warning in JSON']);
        $reference = $store->put('success', [$text->toArray(), $json->toArray()]);
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([]),
            plugins: [new ContextOffloader($store)],
        ));
        $retrieve = static fn (array $selection): mixed => $agent->callTool(
            'retrieve_offloaded_content',
            ['reference' => ' ' . $reference . ' ', ...$selection],
        );

        self::assertSame("[Lines 1-2 of 8]\n\n  1| start\n  2| warning first", $retrieve(['context_lines' => 2]));
        self::assertSame(
            "[1 match for /warning/ in lines 3-5]\n\n  3| context\n> 4| warning second\n  5| end",
            $retrieve(['pattern' => 'warning', 'line_range' => ['start' => 3, 'end' => 5], 'context_lines' => 1]),
        );
        self::assertSame(
            "[1 match for /in JSON/]\n\n> 7|     \"message\": \"warning in JSON\"",
            $retrieve(['pattern' => 'in JSON', 'context_lines' => 0]),
        );
        $result = $agent->callToolResult('retrieve_offloaded_content', ['reference' => $reference]);
        self::assertEquals([$text, $json], $result->content);

        $invalid = $agent->callToolResult('retrieve_offloaded_content', [
            'reference' => $reference,
            'line_range' => ['start' => 4, 'end' => 2],
        ]);
        self::assertSame('error', $invalid->status);
        self::assertStringContainsString('must be <=', $invalid->error?->getMessage() ?? '');
    }

    public function testBinaryRetrievalPreservesBytesAndRejectsTextSelectors(): void
    {
        $store = new InMemoryOffloadedContentStore();
        $image = new ImageBlock('png', ['bytes' => "\x89PNG"]);
        $reference = $store->put('success', [$image->toArray()], 'image/png');
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), plugins: [new ContextOffloader($store)]));

        $full = $agent->callToolResult('retrieve_offloaded_content', ['reference' => $reference]);
        self::assertSame('success', $full->status);
        self::assertEquals([$image], $full->content);

        $filtered = $agent->callToolResult('retrieve_offloaded_content', ['reference' => $reference, 'pattern' => 'PNG']);
        self::assertSame('error', $filtered->status);
        self::assertStringContainsString('Request the full reference for binary content.', $filtered->error?->getMessage() ?? '');
    }

    public function testRuntimeOffloadingFollowsUserHooksAndKeepsUnknownSourcesInHistory(): void
    {
        $storage = new InMemoryStorage();
        $offloader = new ContextOffloader(maxResultTokens: 6, previewTokens: 4, shouldOffload: static fn () => async(static fn (): bool => true));
        $model = new AgenticScriptedModel([Events::toolUse('late_tool', 'out', '{}'), Events::text('done')]);
        $image = new ImageBlock('png', ['url' => 'https://example.test/image.png']);
        $text = 'START ' . str_repeat('Ω', 60) . ' END';
        $seen = null;
        $agent = new Agent(new AgentConfig(
            model: $model,
            plugins: [$offloader],
            storage: $storage,
            hooks: [AfterToolCallEvent::class => static function (AfterToolCallEvent $event) use (&$seen, $text, $image): void {
                $seen = $event->result->content[0];
                $event->result = new ToolResultBlock($event->toolUse->toolUseId, 'success', [new TextBlock($text), $image]);
            }],
        ));
        $agent->toolRegistry()->add(new FunctionTool('late_tool', 'A tool registered after construction.', [], static fn (): string => 'original'));

        self::assertSame('done', $agent->invoke('call the tool')->text());
        self::assertInstanceOf(TextBlock::class, $seen);
        self::assertSame('original', $seen->text);
        $result = $model->inputs[1][2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $result);
        self::assertInstanceOf(TextBlock::class, $result->content[0]);
        self::assertStringContainsString('START Ω', $result->content[0]->text);
        self::assertStringContainsString('Ω END', $result->content[0]->text);
        self::assertSame($image, $result->content[1]);
        $keys = $storage->list();
        self::assertCount(2, $keys);
        self::assertStringStartsWith('offloader/', $keys[0]);
        $stored = $offloader->retrieve(basename($keys[0]), $agent)?->blocks()[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $stored);
        self::assertSame($text, $stored->text);
    }

    public function testOffloadedReferencesExpireAfterInactiveCyclesAndRefreshOnRetrieval(): void
    {
        $storage = new InMemoryStorage();
        $plugin = new ContextOffloader(maxResultTokens: 8, previewTokens: 1, evictAfterCycles: 2);
        $tool = new FunctionTool('large_result', 'Return a large result.', [], static fn (): string => str_repeat('text ', 50));
        $model = new AgenticScriptedModel([Events::toolUse('large_result', 'large', '{}'), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool], plugins: [$plugin], storage: $storage));
        $agent->invoke('store it');
        $keys = $storage->list();
        self::assertCount(2, $keys);

        $agent->eventLoopMetrics()->cycleCount += 2;
        $ref = basename($keys[0]);
        self::assertSame(str_repeat('text ', 50), $agent->callTool('retrieve_offloaded_content', ['reference' => $ref]));
        $agent->invoke('keep the recent reference');
        self::assertSame([$keys[0]], $storage->list());
        $agent->eventLoopMetrics()->cycleCount += 3;
        $agent->invoke('expire the inactive reference');
        self::assertSame([], $storage->list());
    }

    public function testOffloadingPreservesDelegatedFinalAnswersAndRollsBackPartialStorage(): void
    {
        $store = new class implements OffloadedContentStore {
            public int $writes = 0;
            /** @var list<string> */
            public array $removed = [];

            public function put(string $status, array $content, string $contentType = OffloadedContent::DEFAULT_CONTENT_TYPE): string
            {
                if ($this->writes++ > 0) {
                    throw new \RuntimeException('Storage unavailable.');
                }

                return 'aggregate';
            }

            public function get(string $reference): ?OffloadedContent
            {
                return null;
            }

            public function remove(string $reference): void
            {
                $this->removed[] = $reference;
            }
        };
        $plugin = new ContextOffloader($store, maxResultTokens: 5, previewTokens: 1);
        $text = str_repeat('unmodified ', 80);
        $child = new Agent(new AgentConfig(new ScriptedModel([Events::text($text)]), name: 'child'));
        $delegate = new Agent(new AgentConfig(
            new ScriptedModel([Events::toolUse('delegate', 'out', '{"input":"finish"}')]),
            tools: [$child->asTool(name: 'delegate', delegate: true)],
            plugins: [$plugin],
        ));
        self::assertSame($text, $delegate->invoke('delegate now')->text());
        self::assertSame(0, $store->writes);

        $tool = new FunctionTool('ordinary', 'Return a large result.', [], static fn (): string => $text);
        $model = new AgenticScriptedModel([Events::toolUse('ordinary', 'out', '{}'), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool], plugins: [$plugin]));
        self::assertSame('done', $agent->invoke('use the tool')->text());
        self::assertSame(['aggregate'], $store->removed);
        $ordinary = $model->inputs[1][2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $ordinary);
        self::assertInstanceOf(TextBlock::class, $ordinary->content[0]);
        self::assertSame($text, $ordinary->content[0]->text);
    }
}
