<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Storage\InMemoryStorage;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\VendedPlugins\ContextOffloader;
use Strands\VendedPlugins\StorageOffloadedContentStore;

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
}
