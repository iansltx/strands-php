<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Bidi\Models\ConnectionTimeoutError;
use Strands\Bidi\Models\JsonTransport;
use Strands\Bidi\Models\OpenAILiveDelegationConfig;
use Strands\Bidi\Models\OpenAILiveModel;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\ToolSpec;

final class CurrentOpenAILiveTest extends TestCase
{
    public function testResponsesDelegationGroupsCallsAndKeepsPendingToolsAcrossAFork(): void
    {
        $requests = [];
        $sent = [];
        $transport = $this->createMock(JsonTransport::class);
        $transport->expects(self::exactly(2))->method('connect')->willReturnCallback(static function (RequestInterface $request) use (&$requests): void {
            self::assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
            $requests[] = $request->getUri()->getPath();
        });
        $transport->expects(self::exactly(2))->method('close');
        $transport->method('send')->willReturnCallback(static function (array $frame) use (&$sent): void {
            $sent[] = $frame;
        });
        $transport->method('receive')->willReturnOnConsecutiveCalls(
            ['type' => 'session.started', 'session' => ['id' => 'session-1', 'model' => 'live-experimental']],
            ['type' => 'session.input_transcript.delta', 'delta' => 'Help'],
            ['type' => 'session.output_audio.delta', 'delta' => 'AQI='],
            self::delegate(['type' => 'response.created', 'response' => ['id' => 'resp-1']]),
            self::delegate(['type' => 'response.output_text.delta', 'item_id' => 'txt', 'content_index' => 0, 'delta' => 'Checking']),
            self::delegate(['type' => 'response.output_text.done', 'item_id' => 'txt', 'content_index' => 0, 'text' => 'Checking']),
            self::delegate(['type' => 'response.output_item.done', 'item' => ['type' => 'function_call', 'name' => 'lookup', 'call_id' => 'first', 'arguments' => '{"key":1}']]),
            self::delegate(['type' => 'response.output_item.done', 'item' => ['type' => 'function_call', 'name' => 'lookup', 'call_id' => 'second', 'arguments' => '{"key":2}']]),
            self::delegate(['type' => 'response.completed', 'response' => ['id' => 'resp-1', 'usage' => [
                'input_tokens' => 5, 'output_tokens' => 8, 'total_tokens' => 13,
                'input_tokens_details' => ['cached_tokens' => 3], 'output_tokens_details' => ['reasoning_tokens' => 4],
            ]]]),
            ['type' => 'session.closed', 'reason' => 'expired'],
            ['type' => 'session.started', 'session' => ['id' => 'session-2', 'model' => 'live-experimental']],
            ['type' => 'session.closed', 'reason' => 'close_requested'],
        );
        $model = new OpenAILiveModel(
            'live-experimental',
            new OpenAILiveDelegationConfig('responses-test', 'Use tools for lookups.', 64),
            'test-key',
            voice: ['id' => 'custom-voice'],
            transport: $transport,
            endpoint: 'wss://example.test/v1/live/sessions',
        );
        self::assertFalse($model->connectionConfig()->autoRestart);
        $model->start('Speak clearly.', [new ToolSpec('lookup', 'Look up a value.', ['type' => 'object'])], [Message::user('Earlier')]);
        $model->send(new AudioDelta('pcm', ['bytes' => "\x01\x02"]));
        $model->send(new BidiMessage([new TextBlock('Help'), new ImageBlock('png', ['bytes' => 'image'])]));
        $events = [];
        try {
            foreach ($model->receive() as $event) {
                $events[] = $event->toArray();
                if ($event instanceof BidiToolUseBlocksEvent) {
                    self::assertSame(['first', 'second'], array_column($event->toolUses, 'toolUseId'));
                }
            }
            self::fail('Expected the expiration to be reported.');
        } catch (ConnectionTimeoutError) {
            $model->restart(null, [], []);
        }
        $model->send(new BidiMessage([new ToolResultBlock('first', 'success', [new JsonBlock(['answer' => 1])])]));
        $last = end($sent);
        self::assertIsArray($last);
        self::assertSame('response.item.create', $last['type']);
        $model->send(new BidiMessage([new ToolResultBlock('second', 'success', [
            new DocumentBlock('evidence', 'pdf', ['bytes' => 'pdf']),
        ])]));
        $model->stop();

        self::assertSame(['/v1/live/sessions', '/v1/live/sessions/session-1/fork'], $requests);
        $session = $sent[0]['session'];
        self::assertSame('Speak clearly.', $session['instructions']);
        self::assertTrue($session['store']);
        self::assertSame('custom-voice', $session['audio']['output']['voice']['id']);
        self::assertSame('Earlier', $session['input'][0]['content'][0]['text']);
        self::assertSame('Use tools for lookups.', $session['delegation']['responses']['instructions']);
        self::assertSame('lookup', $session['delegation']['responses']['tools'][0]['name']);
        self::assertSame(['type' => 'session.input_audio.append', 'audio' => 'AQI='], $sent[1]);
        self::assertSame('data:image/png;base64,aW1hZ2U=', $sent[2]['item']['content'][1]['image_url']);
        self::assertSame(['audio' => ['format' => ['type' => 'audio/pcm', 'rate' => 24_000]]], $sent[4]['session']);
        self::assertSame('evidence.pdf', $sent[6]['item']['output'][1]['filename']);
        self::assertSame('data:application/pdf;base64,cGRm', $sent[6]['item']['output'][1]['file_data']);
        self::assertSame(['response.create', 'session.close'], array_column(array_slice($sent, 7), 'type'));

        $eventTypes = array_column($events, 'type');
        self::assertContains('bidi_audio_delta', $eventTypes);
        self::assertContains('bidi_transcript_delta', $eventTypes);
        self::assertContains('bidi_text_delta', $eventTypes);
        $usage = array_search('bidi_usage', $eventTypes, true);
        self::assertIsInt($usage);
        self::assertSame(13, $events[$usage]['total_tokens']);
        self::assertSame(['cache_read' => 3], $events[$usage]['input_token_details']);
        self::assertSame(['reasoning' => 4], $events[$usage]['output_token_details']);
    }

    /**
     * @param array<string, mixed> $nested
     * @return array<string, mixed>
     */
    private static function delegate(array $nested): array
    {
        return ['type' => 'response.event', 'delegation_id' => 'delegate-1', 'event' => $nested];
    }
}
