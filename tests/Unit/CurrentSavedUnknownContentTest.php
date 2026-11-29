<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\Snapshot;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\UnknownBlock;
use Strands\Models\OpenAIModel;
use Strands\Session\SnapshotSessionManager;
use Strands\Storage\InMemoryStorage;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;

final class CurrentSavedUnknownContentTest extends TestCase
{
    public function testRestoresTopLevelAndNestedBlocksAndPreservesTheirJsonShapeOnTheNextSave(): void
    {
        $payload = [
            ['role' => 'user', 'trackingId' => 'durable', 'content' => [
                ['text' => 'known question'],
                ['futureBlock' => ['options' => new \stdClass(), 'values' => [], 'tag' => 'opaque top']],
            ]],
            Message::assistant(new ToolUseBlock('lookup', 'old-call', []))->toArray(),
            ['role' => 'user', 'content' => [[
                'toolResult' => ['toolUseId' => 'old-call', 'status' => 'success', 'content' => [['futureResult' => new \stdClass()]]],
            ]]],
        ];
        $log = tempnam(sys_get_temp_dir(), 'strands-unknown-content-');
        self::assertIsString($log);
        $previous = ini_set('error_log', $log);
        try {
            $snapshot = Snapshot::fromArray(['messages' => $payload]);
            $storage = new SnapshotSessionManager('compatibility', new InMemoryStorage());
            $model = new AgenticScriptedModel([Events::text('response')]);
            $agent = new Agent(new AgentConfig($model, sessionManager: $storage, autoLoadSession: false, autoSaveSession: false));
            $id = $storage->save('compatibility', $snapshot);
            $restored = $storage->load('compatibility', $id);
            $messages = $restored->messages;
            self::assertSame('durable', $messages[0]->trackingId);
            self::assertInstanceOf(UnknownBlock::class, $messages[0]->content[1]);
            self::assertSame('unknownBlock', $messages[0]->content[1]->type());
            self::assertIsObject($messages[0]->content[1]->data['futureBlock']->options);
            self::assertSame([], $messages[0]->content[1]->data['futureBlock']->values);
            self::assertInstanceOf(ToolResultBlock::class, $messages[2]->content[0]);
            self::assertInstanceOf(UnknownBlock::class, $messages[2]->content[0]->content[0]);
            self::assertSame('{"futureResult":{}}', Json::encode($messages[2]->content[0]->content[0]));
            self::assertSame(Json::encode($snapshot->toArray()['messages']), Json::encode($restored->toArray()['messages']));

            $agent->loadSnapshot($restored);
            self::assertSame('response', $agent->invoke('continue')->text());
            $input = $model->inputs[0];
            self::assertSame('known question', $input[0]->text());
            self::assertCount(1, $input[0]->content);
            self::assertInstanceOf(ToolResultBlock::class, $input[2]->content[0]);
            self::assertSame('old-call', $input[2]->content[0]->toolUseId);
            self::assertSame([['text' => '[unsupported content omitted]']], $input[2]->content[0]->toArray()['toolResult']['content']);
            self::assertInstanceOf(UnknownBlock::class, $agent->messages()[0]->content[1]);
            self::assertStringContainsString('futureBlock', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            unlink($log);
        }
    }

    public function testStrictParserContinuesToRejectUnknownCallerDataInsideToolResults(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown content block data');
        Message::fromArray(['role' => 'user', 'content' => [[
            'toolResult' => ['toolUseId' => 'old', 'status' => 'success', 'content' => [['futureBlock' => []]]],
        ]]]);
    }

    public function testDirectProviderCallsExcludeOpaqueDataAndKeepToolResultsWellFormed(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"choices":[{"message":{"content":"ok"}}]}')]));
        $stack->push(Middleware::history($history));
        $model = new OpenAIModel('key', client: new Client(['handler' => $stack]));
        $future = new UnknownBlock(['future' => ['secret' => 'opaque-value']]);
        iterator_to_array($model->stream([
            Message::user([$future, new TextBlock('known')]),
            Message::assistant(new ToolUseBlock('lookup', 'call', [])),
            Message::user(new ToolResultBlock('call', 'success', [$future])),
        ]));
        $body = (string) $history[0]['request']->getBody();
        self::assertStringNotContainsString('opaque-value', $body);
        $messages = Json::decodeObject($body)['messages'];
        self::assertSame('known', $messages[0]['content']);
        self::assertSame('call', $messages[2]['tool_call_id']);
        self::assertSame('[unsupported content omitted]', $messages[2]['content']);
    }
}
