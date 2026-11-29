<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\Client\WebsocketConnector;
use Amp\Websocket\Client\WebsocketHandshake;
use Amp\Websocket\WebsocketMessage;
use PHPUnit\Framework\TestCase;
use Strands\Bidi\Models\GoogleGeminiLiveModel;
use Strands\Bidi\Models\WebSocketTransport;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

final class CurrentGeminiLiveTest extends TestCase
{
    public function testLiveSessionResumesAtATurnBoundaryAndRetainsToolAndMediaSupport(): void
    {
        $firstSent = [];
        $secondSent = [];
        $first = $this->socket([
            ['setupComplete' => []],
            ['serverContent' => [
                'inputTranscription' => ['text' => 'Check it.', 'finished' => true],
                'modelTurn' => ['parts' => [
                    ['text' => 'reasoning', 'thought' => true],
                    ['inlineData' => ['mimeType' => 'audio/pcm;rate=24000', 'data' => 'AAE=']],
                ]],
            ]],
            ['toolCall' => ['functionCalls' => [['id' => 'one', 'name' => 'lookup', 'args' => ['value' => 1]]]]],
            ['sessionResumptionUpdate' => ['resumable' => true, 'newHandle' => 'mock-handle']],
            ['goAway' => ['timeLeft' => '4.5s']],
            ['serverContent' => ['turnComplete' => true], 'usageMetadata' => [
                'promptTokenCount' => 6, 'responseTokenCount' => 5, 'totalTokenCount' => 11, 'cachedContentTokenCount' => 1,
                'promptTokensDetails' => [['modality' => 'AUDIO', 'tokenCount' => 4]],
            ]],
        ], $firstSent, 4);
        $second = $this->socket([
            ['setupComplete' => []],
            ['serverContent' => ['modelTurn' => ['parts' => [['text' => 'continued']]], 'turnComplete' => true]],
            null,
        ], $secondSent, 1);
        $connector = $this->createMock(WebsocketConnector::class);
        $connector->expects(self::exactly(2))->method('connect')->with(self::callback(static function (WebsocketHandshake $request): bool {
            return $request->getHeader('x-goog-api-key') === 'mock-key' && $request->getUri()->getHost() === 'example.test';
        }))->willReturnOnConsecutiveCalls($first, $second);
        $model = new GoogleGeminiLiveModel(
            'test-live',
            apiKey: 'mock-key',
            voice: 'Puck',
            transport: new WebSocketTransport($connector),
            endpoint: 'wss://example.test/live',
            realtimeTextInput: true,
        );
        $model->start('Be helpful.', [new ToolSpec('lookup', 'Look up a value.')], [Message::user('prior turn')]);
        $model->send(new AudioDelta('pcm', ['bytes' => "\x00\x01"]));
        $events = [];
        foreach ($model->receive() as $event) {
            $events[] = $event->toArray();
            if ($event instanceof BidiToolUseBlocksEvent) {
                $model->send(new BidiMessage([new ToolResultBlock($event->toolUses[0]->toolUseId, 'success', [new TextBlock('found')])]));
            }
        }
        $model->stop();

        self::assertSame('models/test-live', $firstSent[0]['setup']['model']);
        self::assertTrue($firstSent[0]['setup']['historyConfig']['initialHistoryInClientContent']);
        self::assertSame('lookup', $firstSent[0]['setup']['tools'][0]['functionDeclarations'][0]['name']);
        self::assertSame('prior turn', $firstSent[1]['clientContent']['turns'][0]['parts'][0]['text']);
        self::assertSame(['data' => 'AAE=', 'mimeType' => 'audio/pcm;rate=16000'], $firstSent[2]['realtimeInput']['audio']);
        self::assertSame(['id' => 'one', 'name' => 'lookup', 'response' => ['text' => 'found']], $firstSent[3]['toolResponse']['functionResponses'][0]);
        self::assertSame('mock-handle', $secondSent[0]['setup']['sessionResumption']['handle']);
        self::assertArrayNotHasKey('historyConfig', $secondSent[0]['setup']);

        $eventTypes = array_column($events, 'type');
        self::assertContains('bidi_audio_delta', $eventTypes);
        self::assertContains('bidi_reasoning_delta', $eventTypes);
        $restart = array_search('bidi_connection_restart', $eventTypes, true);
        self::assertIsInt($restart);
        self::assertSame('scheduled', $events[$restart]['reason']);
        self::assertSame('bidi_usage', $events[$restart - 1]['type']);
        self::assertSame(4, $events[$restart - 1]['input_token_details']['audio']);
        self::assertSame('bidi_connection_start', $events[$restart + 1]['type']);
        self::assertSame('continued', $events[$restart + 4]['delta']);
    }

    /**
     * @param list<array<string, mixed>|null> $events
     * @param list<array<string, mixed>> $sent
     * @param positive-int $sendCount
     */
    private function socket(array $events, array &$sent, int $sendCount): WebsocketConnection
    {
        $socket = $this->createMock(WebsocketConnection::class);
        $socket->expects(self::exactly(count($events)))->method('receive')->willReturnOnConsecutiveCalls(...array_map(
            static fn (?array $event): ?WebsocketMessage => $event === null ? null : WebsocketMessage::fromBinary(Json::encode($event)),
            $events,
        ));
        $socket->expects(self::exactly($sendCount))->method('sendText')->willReturnCallback(static function (string $data) use (&$sent): void {
            $sent[] = Json::decodeObject($data);
        });
        $socket->expects(self::once())->method('close');

        return $socket;
    }
}
