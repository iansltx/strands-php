<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\Client\WebsocketConnector;
use Amp\Websocket\Client\WebsocketHandshake;
use Amp\Websocket\WebsocketMessage;
use PHPUnit\Framework\TestCase;
use Strands\Bidi\Models\OpenAIRealtimeModel;
use Strands\Bidi\Models\WebSocketTransport;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

final class CurrentOpenAIRealtimeTest extends TestCase
{
    public function testWebSocketSessionStreamsAudioTextAndBatchedFunctionResults(): void
    {
        $calls = [
            ['type' => 'response.created', 'response' => ['id' => 'r1']],
            ['type' => 'response.output_audio.delta', 'response_id' => 'r1', 'delta' => 'AAE='],
            ['type' => 'response.output_audio_transcript.delta', 'response_id' => 'r1', 'delta' => 'I can check.'],
            $this->toolCall('first'),
            $this->toolCall('second'),
            ['type' => 'response.done', 'response' => ['id' => 'r1', 'usage' => [
                'input_tokens' => 10, 'output_tokens' => 5, 'total_tokens' => 15,
                'input_token_details' => ['cached_tokens' => 2],
            ]]],
            ['type' => 'response.created', 'response' => ['id' => 'r2']],
            ['type' => 'response.done', 'response' => ['id' => 'r2', 'output' => [[
                'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.']],
            ]]]],
        ];
        $socket = $this->createMock(WebsocketConnection::class);
        $socket->expects(self::exactly(count($calls) + 1))->method('receive')->willReturnOnConsecutiveCalls(
            ...[...array_map(static fn (array $event): WebsocketMessage => WebsocketMessage::fromText(Json::encode($event)), $calls), null],
        );
        $sent = [];
        $socket->expects(self::atLeastOnce())->method('sendText')->willReturnCallback(static function (string $json) use (&$sent): void {
            $sent[] = Json::decodeObject($json);
        });
        $socket->expects(self::once())->method('close');
        $connector = $this->createMock(WebsocketConnector::class);
        $connector->expects(self::once())->method('connect')->with(self::callback(static function (WebsocketHandshake $request): bool {
            return (string) $request->getUri() === 'wss://example.test/realtime?model=gpt-realtime'
                && $request->getHeader('Authorization') === 'Bearer mock-key';
        }))->willReturn($socket);
        $model = new OpenAIRealtimeModel(
            apiKey: 'mock-key',
            transcriptionModelId: 'gpt-4o-transcribe',
            transport: new WebSocketTransport($connector),
            endpoint: 'wss://example.test/realtime',
        );
        $model->start('Check the report.', [new ToolSpec('check', 'Check a section.')], [Message::user('Earlier question')]);
        $model->send(new BidiMessage([new TextBlock('Review this.'), new ImageBlock('png', ['bytes' => "\x00\x01"])]));
        $model->send(new AudioDelta('pcm', ['bytes' => "\x00\x01"]));
        $events = [];
        foreach ($model->receive() as $event) {
            $events[] = $event->toArray();
            if ($event instanceof BidiToolUseBlocksEvent) {
                $use = $event->toolUses[0];
                $model->send(new BidiMessage([new ToolResultBlock($use->toolUseId, 'success', [new TextBlock('checked')])]));
                self::assertSame(1, count(array_filter($sent, static fn (array $item): bool => $item['type'] === 'response.create')));
            }
        }
        $model->stop();

        self::assertSame([
            'session.update', 'conversation.item.create', 'conversation.item.create', 'response.create',
            'input_audio_buffer.append', 'conversation.item.create', 'conversation.item.create', 'response.create',
        ], array_column($sent, 'type'));
        self::assertSame('object', $sent[0]['session']['tools'][0]['parameters']['type']);
        self::assertSame('Check the report.', $sent[0]['session']['instructions']);
        self::assertSame('gpt-4o-transcribe', $sent[0]['session']['audio']['input']['transcription']['model']);
        self::assertSame('Earlier question', $sent[1]['item']['content'][0]['text']);
        self::assertSame('data:image/png;base64,AAE=', $sent[2]['item']['content'][1]['image_url']);
        self::assertSame('AAE=', $sent[4]['audio']);
        self::assertSame('[{"text":"checked"}]', $sent[6]['item']['output']);
        self::assertSame([
            'bidi_connection_start', 'bidi_response_start', 'bidi_audio_start', 'bidi_audio_delta',
            'bidi_transcript_start', 'bidi_transcript_delta', 'bidi_tool_use_blocks', 'bidi_tool_use_blocks',
            'bidi_audio_stop', 'bidi_transcript_stop', 'bidi_usage', 'bidi_response_stop',
            'bidi_response_start', 'bidi_text_start', 'bidi_text_delta', 'bidi_text_stop', 'bidi_response_stop',
        ], array_column($events, 'type'));
        self::assertSame(2, $events[10]['input_token_details']['cache_read']);
        self::assertSame('Done.', $events[14]['delta']);
    }

    public function testDisablingAutomaticTurnDetectionFailsBeforeConnecting(): void
    {
        $connector = $this->createMock(WebsocketConnector::class);
        $connector->expects(self::never())->method('connect');
        $model = new OpenAIRealtimeModel(
            apiKey: 'mock-key',
            params: ['audio' => ['input' => ['turn_detection' => ['create_response' => false]]]],
            transport: new WebSocketTransport($connector),
        );

        $this->expectException(\InvalidArgumentException::class);
        $model->start();
    }

    /** @return array<string, mixed> */
    private function toolCall(string $id): array
    {
        return ['type' => 'response.output_item.done', 'item' => [
            'type' => 'function_call', 'status' => 'completed', 'call_id' => $id, 'name' => 'check', 'arguments' => '{}',
        ]];
    }
}
