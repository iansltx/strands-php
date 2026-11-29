<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolReferenceBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\StreamOptions;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tools\ToolSpec;

final class CurrentDeferredToolModelTest extends TestCase
{
    public function testNativeDeferralKeepsFullDefinitionsAndReplaysReferencesWhenValid(): void
    {
        $response = static fn (): Response => new Response(200, [], Json::encode([
            'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn',
        ]));
        $stack = HandlerStack::create(new MockHandler([$response(), $response(), $response()]));
        $history = [];
        $stack->push(Middleware::history($history));
        $model = new AnthropicModel('test', 'claude-opus-5-5', new Client(['handler' => $stack]), ['cacheTools' => true]);
        [$load, $lookup] = self::specs();
        $options = new StreamOptions(toolSpecs: [$load, $lookup], deferredTools: ['lookup']);
        $reference = new ToolReferenceBlock('lookup');
        $original = self::messages([$reference]);

        iterator_to_array($model->stream($original, $options));
        iterator_to_array($model->stream(self::messages([new TextBlock('Reminder.'), $reference]), $options));
        iterator_to_array($model->stream($original, new StreamOptions(toolSpecs: [$load])));

        self::assertIsArray($history);
        self::assertCount(3, $history);
        $first = Json::decodeObject((string) $history[0]['request']->getBody());
        self::assertSame('native', $model->modelInfo()->capabilities->deferredToolLoading);
        self::assertSame($lookup->inputSchema, $first['tools'][1]['input_schema']);
        self::assertTrue($first['tools'][1]['defer_loading']);
        self::assertArrayNotHasKey('cache_control', $first['tools'][1]);
        self::assertSame(['type' => 'ephemeral'], $first['tools'][0]['cache_control']);
        self::assertStringContainsString("- lookup: Find a record.", $first['tools'][0]['description']);
        self::assertSame([['type' => 'tool_reference', 'tool_name' => 'lookup']], $first['messages'][2]['content'][0]['content']);

        $second = Json::decodeObject((string) $history[1]['request']->getBody());
        self::assertSame([
            ['type' => 'text', 'text' => 'Reminder.'],
            ['type' => 'text', 'text' => 'lookup parameters: ' . Json::encode($lookup->inputSchema)],
        ], $second['messages'][2]['content'][0]['content']);

        $third = Json::decodeObject((string) $history[2]['request']->getBody());
        self::assertSame(
            "Loaded tool lookup, which this request doesn't include.",
            $third['messages'][2]['content'][0]['content'],
        );
        $originalResult = $original[2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $originalResult);
        self::assertSame($reference, $originalResult->content[0]);
        self::assertEquals($original[2], Message::fromArray($original[2]->toArray()));
    }

    public function testGenericModelsReceiveStubsAndTheOriginalSchemaInLoadedResults(): void
    {
        $model = new AgenticScriptedModel([Events::text('result')]);
        [$load, $lookup] = self::specs();
        $options = new StreamOptions(toolSpecs: [$load, $lookup], deferredTools: ['lookup']);
        $messages = self::messages([new ToolReferenceBlock('lookup')]);

        iterator_to_array($model->streamAggregated($messages, $options));

        self::assertSame('stubs', $model->modelInfo()->capabilities->deferredToolLoading);
        $sent = $model->options[0]->toolSpecs ?? [];
        self::assertSame($load, $sent[0]);
        self::assertSame(['type' => 'object'], $sent[1]->inputSchema);
        self::assertStringContainsString('Call load_tools with this name', $sent[1]->description);
        $result = $model->inputs[0][2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $result);
        self::assertEquals([new TextBlock('lookup parameters: ' . Json::encode($lookup->inputSchema))], $result->content);
        self::assertSame($lookup, $options->toolSpecs[1]);
    }

    /** @return array{ToolSpec, ToolSpec} */
    private static function specs(): array
    {
        return [new ToolSpec('load_tools', 'Load schemas.'), new ToolSpec('lookup', 'Find a record.', [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'string']],
            'required' => ['id'],
        ])];
    }

    /**
     * @param list<TextBlock|ToolReferenceBlock> $result
     * @return list<Message>
     */
    private static function messages(array $result): array
    {
        return [
            Message::user('Find the record.'),
            Message::assistant(new ToolUseBlock('load_tools', 'load', ['names' => ['lookup']])),
            Message::user(new ToolResultBlock('load', 'success', $result)),
        ];
    }
}
