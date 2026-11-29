<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\ReadableIterableStream;
use Amp\Cancellation;
use Amp\DeferredFuture;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\TimeoutCancellation;
use PHPUnit\Framework\TestCase;
use Strands\Bidi\Models\BedrockNovaSonicModel;
use Strands\Bidi\Models\NovaSonicHttpTransport;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiAudioDeltaEvent;
use Strands\Bidi\Types\BidiBargeInEvent;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiResponseStopEvent;
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Bidi\Types\BidiTranscriptDeltaEvent;
use Strands\Bidi\Types\BidiUsageEvent;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Models\AwsEventStreamDecoder;
use Strands\Models\AwsEventStreamEncoder;
use Strands\Models\AwsEventStreamFrame;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

use function Amp\async;

final class CurrentNovaSonicTest extends TestCase
{
    public function testSendsSignedDuplexFramesAndReceivesAudioWhileInputStaysOpen(): void
    {
        $audioArrived = new DeferredFuture();
        $uploadComplete = new DeferredFuture();
        $transcriptStarted = new DeferredFuture();
        $frames = [];
        $http = $this->createMock(DelegateHttpClient::class);
        $http->expects(self::once())->method('request')->willReturnCallback(static function (
            Request $request,
            Cancellation $cancellation,
        ) use (
            $audioArrived,
            $uploadComplete,
            &$frames,
        ): Response {
            self::assertSame(['2'], $request->getProtocolVersions());
            self::assertSame('POST', $request->getMethod());
            self::assertSame('/model/amazon.nova-2-sonic-v1%3A0/invoke-with-bidirectional-stream', $request->getUri()->getPath());
            self::assertSame('application/vnd.amazon.eventstream', $request->getHeader('content-type'));
            self::assertSame('test-session', $request->getHeader('x-amz-security-token'));
            self::assertStringEndsWith('Signature=d9d277843c815faca118a9e5a3e9085f96c756c24b4816c701377ebb40aae6a2', $request->getHeader('authorization') ?? '');
            self::assertNull($request->getBody()->getContentLength());
            $input = $request->getBody()->getContent();
            $first = $input->read($cancellation);
            self::assertIsString($first);
            $frames[] = self::decodeUpload($first);
            async(static function () use ($input, $cancellation, $audioArrived, $uploadComplete, &$frames): void {
                try {
                    while (($chunk = $input->read($cancellation)) !== null) {
                        [$frame, $event] = self::decodeUpload($chunk);
                        $frames[] = [$frame, $event];
                        if (isset($event['event']['audioInput']) && !$audioArrived->isComplete()) {
                            $audioArrived->complete(null);
                        }
                    }
                    $uploadComplete->complete(null);
                } catch (\Throwable $error) {
                    $uploadComplete->error($error);
                }
            });
            $download = static function () use ($audioArrived): \Generator {
                $first = self::download(['contentStart' => ['role' => 'USER', 'type' => 'TEXT', 'contentId' => 'input']]);
                yield substr($first, 0, 5);
                yield substr($first, 5) . self::download(['textOutput' => ['contentId' => 'input', 'content' => 'Hi']]);
                $audioArrived->getFuture()->await(new TimeoutCancellation(2));
                yield self::download(['textOutput' => ['contentId' => 'input', 'content' => 'there']]);
                yield self::download(['contentStart' => ['role' => 'TOOL', 'type' => 'TOOL', 'contentId' => 'tool']]);
                yield self::download(['toolUse' => ['toolName' => 'weather', 'toolUseId' => 't1', 'content' => '{"city":"London"}']]);
                yield self::download(['contentStart' => ['role' => 'ASSISTANT', 'type' => 'TEXT', 'contentId' => 'said',
                    'additionalModelFields' => '{"generationStage":"SPECULATIVE"}']]);
                yield self::download(['textOutput' => ['contentId' => 'said', 'content' => 'Clear skies']]);
                yield self::download(['contentStart' => ['role' => 'ASSISTANT', 'type' => 'TEXT', 'contentId' => 'duplicate',
                    'additionalModelFields' => '{"generationStage":"FINAL"}']]);
                yield self::download(['textOutput' => ['contentId' => 'duplicate', 'content' => 'Discard this duplicate']]);
                yield self::download(['contentStart' => ['role' => 'ASSISTANT', 'type' => 'AUDIO', 'contentId' => 'speech']]);
                yield self::download(['audioOutput' => ['content' => base64_encode("\x05\x06")]]);
                yield self::download(['usageEvent' => ['details' => ['delta' => [
                    'input' => ['speechTokens' => 3, 'textTokens' => 2], 'output' => ['speechTokens' => 4, 'textTokens' => 1],
                ]]]]);
                yield self::download(['contentEnd' => ['type' => 'AUDIO', 'contentId' => 'speech', 'stopReason' => 'END_TURN']]);
                yield self::download(['contentEnd' => ['type' => 'TEXT', 'contentId' => 'other', 'stopReason' => 'INTERRUPTED']]);
            };

            return new Response('2', 200, null, [], new ReadableIterableStream($download()), $request);
        });
        $transport = new NovaSonicHttpTransport(
            'us-east-1',
            'test-access',
            'test-secret',
            'test-session',
            $http,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-28T22:00:00.001Z'),
        );
        $model = new BedrockNovaSonicModel('amazon.nova-2-sonic-v1:0', region: 'us-east-1', outputSampleRate: 24_000, transport: $transport);
        $model->start('Speak briefly.', [new ToolSpec('weather', 'Check weather.', ['type' => 'object'])], [Message::user('Prior turn')]);
        $reader = async(static function () use ($model, $transcriptStarted): array {
            $events = [];
            foreach ($model->receive(new TimeoutCancellation(2)) as $event) {
                $events[] = $event;
                if ($event instanceof BidiTranscriptDeltaEvent && !$transcriptStarted->isComplete()) {
                    $transcriptStarted->complete($event->delta);
                }
            }

            return $events;
        });
        try {
            self::assertSame('Hi', $transcriptStarted->getFuture()->await(new TimeoutCancellation(2)));
            self::assertFalse($uploadComplete->isComplete());
            $model->send(new AudioDelta('pcm', ['bytes' => "\x01\x02"]));
            $model->send(new AudioDelta('pcm', ['bytes' => "\x03\x04"]));
            $events = $reader->await(new TimeoutCancellation(2));
            $model->send(new BidiMessage([new ToolResultBlock('t1', 'success', [new JsonBlock(['weather' => 'clear'])])]));
        } finally {
            $model->stop();
        }
        $uploadComplete->getFuture()->await(new TimeoutCancellation(2));

        $signature = $frames[0][0]->headers[':chunk-signature'];
        self::assertIsString($signature);
        self::assertSame('144deb5b881f87623829856ec80502475b49a5d4050674f32d245ebc924a4777', bin2hex($signature));
        self::assertSame(1_795_903_200_000, $frames[0][0]->headers[':date']);
        self::assertSame(['event' => ['sessionStart' => []]], $frames[0][1]);
        $history = $frames[6][1];
        self::assertIsArray($history);
        self::assertSame('Prior turn', $history['event']['textInput']['content']);
        $eventsByType = [];
        foreach ($events as $event) {
            $eventsByType[$event->type()][] = $event->toArray();
        }
        self::assertSame(['Hi', ' there', 'Clear skies'], array_column($eventsByType[BidiTranscriptDeltaEvent::TYPE], 'delta'));
        self::assertSame(base64_encode("\x05\x06"), $eventsByType[BidiAudioDeltaEvent::TYPE][0]['audio']);
        self::assertSame(24_000, $eventsByType[BidiAudioDeltaEvent::TYPE][0]['sample_rate']);
        self::assertSame(['city' => 'London'], $eventsByType[BidiToolUseBlocksEvent::TYPE][0]['tool_uses'][0]['input']);
        self::assertSame(10, $eventsByType[BidiUsageEvent::TYPE][0]['total_tokens']);
        self::assertCount(1, $eventsByType[BidiResponseStopEvent::TYPE]);
        self::assertCount(1, $eventsByType[BidiBargeInEvent::TYPE]);

        $sent = array_values(array_filter(array_column($frames, 1)));
        $audio = array_values(array_filter(array_map(static fn (array $frame): ?array => $frame['event']['audioInput'] ?? null, $sent)));
        self::assertSame([$audio[0]['contentName'], $audio[0]['contentName']], array_column($audio, 'contentName'));
        self::assertSame(['AQI=', 'AwQ='], array_column($audio, 'content'));
        self::assertSame(['event' => ['sessionEnd' => []]], end($sent));
        $final = end($frames);
        self::assertIsArray($final);
        self::assertSame('', $final[0]->payload);
        self::assertArrayHasKey(':chunk-signature', $final[0]->headers);
    }

    /** @param array<string, mixed> $event */
    private static function download(array $event): string
    {
        return AwsEventStreamEncoder::frame(
            AwsEventStreamEncoder::textHeader(':message-type', 'event') . AwsEventStreamEncoder::textHeader(':event-type', 'chunk'),
            Json::encode(['bytes' => base64_encode(Json::encode(['event' => $event]))]),
        );
    }

    /** @return array{AwsEventStreamFrame, array<string, mixed>|null} */
    private static function decodeUpload(string $wire): array
    {
        $signed = AwsEventStreamDecoder::takeFrame($wire);
        self::assertInstanceOf(AwsEventStreamFrame::class, $signed);
        self::assertSame('', $wire);
        if ($signed->payload === '') {
            return [$signed, null];
        }
        $inner = $signed->payload;
        $message = AwsEventStreamDecoder::takeFrame($inner);
        self::assertInstanceOf(AwsEventStreamFrame::class, $message);
        self::assertSame('', $inner);
        self::assertSame('chunk', $message->headers[':event-type']);
        $bytes = Json::decodeObject($message->payload)['bytes'] ?? null;
        self::assertIsString($bytes);
        $data = base64_decode($bytes, true);
        self::assertIsString($data);

        return [$signed, Json::decodeObject($data)];
    }
}
