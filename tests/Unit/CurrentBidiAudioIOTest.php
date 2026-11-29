<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\WritableBuffer;
use Amp\NullCancellation;
use PHPUnit\Framework\TestCase;
use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\IO\AudioDevice;
use Strands\Bidi\IO\AudioDirection;
use Strands\Bidi\IO\AudioIO;
use Strands\Bidi\IO\AudioIOConfig;
use Strands\Bidi\IO\AudioProcessorConfig;
use Strands\Bidi\IO\ConsoleIO;
use Strands\Bidi\Models\AudioCapable;
use Strands\Bidi\Models\AudioConfiguration;
use Strands\Bidi\Models\AudioStreamConfig;
use Strands\Bidi\Models\BedrockNovaSonicModel;
use Strands\Bidi\Models\BidiModel;
use Strands\Bidi\Models\GoogleGeminiLiveModel;
use Strands\Bidi\Models\JsonTransport;
use Strands\Bidi\Models\OpenAILiveDelegationConfig;
use Strands\Bidi\Models\OpenAILiveModel;
use Strands\Bidi\Models\OpenAIRealtimeModel;
use Strands\Bidi\Types\BidiAudioDeltaEvent;
use Strands\Bidi\Types\BidiBargeInEvent;
use Strands\Bidi\Types\BidiTranscriptDeltaEvent;
use Strands\Bidi\Types\BidiTranscriptStartEvent;
use Strands\Bidi\Types\BidiTranscriptStopEvent;

final class CurrentBidiAudioIOTest extends TestCase
{
    public function testSharedDeviceUsesModelFormatsAndClearsPlaybackOnBargeIn(): void
    {
        $formats = AudioConfiguration::pcm(16_000, 24_000);
        $model = $this->createStub(AudioCapable::class);
        $model->method('audioConfiguration')->willReturn($formats);
        $speaker = new WritableBuffer();
        $config = new AudioIOConfig(
            new AudioProcessorConfig(streamDelayMilliseconds: 75),
            console: new ConsoleIO(terminalOutput: $speaker),
            inputDeviceIndex: 0,
            outputDeviceIndex: 2,
        );
        $device = $this->createMock(AudioDevice::class);
        $starts = [];
        $stops = [];
        $device->expects(self::exactly(2))->method('start')->willReturnCallback(static function (
            AudioDirection $direction,
            AudioConfiguration $selectedFormats,
            AudioIOConfig $selectedConfig,
        ) use (
            $formats,
            $config,
            &$starts
): void {
            self::assertSame($formats, $selectedFormats);
            self::assertSame($config, $selectedConfig);
            $starts[] = $direction;
        });
        $device->expects(self::exactly(2))->method('stop')->willReturnCallback(static function (AudioDirection $direction) use (&$stops): void {
            $stops[] = $direction;
        });
        $cancellation = new NullCancellation();
        $device->expects(self::exactly(2))->method('capture')->with($cancellation)->willReturnOnConsecutiveCalls("\x01\x00\x02\x00", null);
        $device->expects(self::once())->method('play')->with("\x11\x00", $cancellation);
        $device->expects(self::once())->method('clearPlayback')->with($cancellation);
        $audio = new AudioIO($config, $device);
        $input = $audio->input();
        $output = $audio->output();
        $agent = new BidiAgent($model);
        $input->start($agent);
        $output->start($agent);
        try {
            $audioDelta = $input->read($cancellation);
            self::assertInstanceOf(\Strands\Bidi\Types\AudioDelta::class, $audioDelta);
            self::assertSame('pcm', $audioDelta->format);
            self::assertSame(['bytes' => "\x01\x00\x02\x00"], $audioDelta->source);
            self::assertNull($input->read($cancellation));
            $output->write(new BidiAudioDeltaEvent(base64_encode("\x11\x00"), 'pcm', 24_000, 1, 'reply'), $cancellation);
            $output->write(new BidiBargeInEvent(), $cancellation);
            $output->write(new BidiTranscriptStartEvent('assistant', 'transcript'), $cancellation);
            $output->write(new BidiTranscriptDeltaEvent('Hello', 'assistant', 'transcript'), $cancellation);
            $output->write(new BidiTranscriptStopEvent('assistant', 'transcript'), $cancellation);
        } finally {
            $input->stop();
            $output->stop();
            $speaker->end();
        }

        self::assertSame([AudioDirection::Input, AudioDirection::Output], $starts);
        self::assertSame($starts, $stops);
        self::assertSame("Assistant: Hello\n", $speaker->buffer());
    }

    public function testDeviceAudioRejectsUndecodableFramesAndProviderFormatChanges(): void
    {
        $model = $this->createStub(AudioCapable::class);
        $model->method('audioConfiguration')->willReturn(AudioConfiguration::pcm(16_000, 24_000));
        $device = $this->createMock(AudioDevice::class);
        $device->expects(self::never())->method('play');
        $audio = new AudioIO(new AudioIOConfig(console: new ConsoleIO(terminalOutput: new WritableBuffer())), $device);
        $output = $audio->output();
        $output->start(new BidiAgent($model));
        try {
            foreach (
                [
                new BidiAudioDeltaEvent('invalid$', 'pcm', 24_000, 1, 'bad-base64'),
                new BidiAudioDeltaEvent('AQ==', 'pcm', 24_000, 1, 'partial-frame'),
                new BidiAudioDeltaEvent('AAA=', 'pcm', 16_000, 1, 'wrong-rate'),
                new BidiAudioDeltaEvent('AAA=', 'opus', 24_000, 1, 'wrong-format'),
                new BidiAudioDeltaEvent('AAA=', 'pcm', 24_000, 2, 'wrong-channels'),
                ] as $event
            ) {
                try {
                    $output->write($event, new NullCancellation());
                    self::fail('Expected a mismatched audio format to fail.');
                } catch (\InvalidArgumentException $error) {
                    self::assertStringContainsString('Audio output', $error->getMessage());
                }
            }
        } finally {
            $output->stop();
        }
    }

    public function testEchoCancellationRejectsStereoAndManualFrameSizes(): void
    {
        $device = $this->createMock(AudioDevice::class);
        $device->expects(self::never())->method('start');
        $audio = new AudioIO(new AudioIOConfig(audioProcessor: true), $device);
        $model = $this->createStub(AudioCapable::class);
        $model->method('audioConfiguration')->willReturn(new AudioConfiguration(
            new AudioStreamConfig('pcm', 16_000, 2),
            new AudioStreamConfig('pcm', 24_000),
        ));
        try {
            $audio->input()->start(new BidiAgent($model));
            self::fail('Expected stereo processing to fail.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('mono input', $error->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('automatic 10 ms frames');
        new AudioIOConfig(audioProcessor: true, outputFramesPerBuffer: 480);
    }

    public function testModelsExposeTheirConfiguredStreamRates(): void
    {
        $gemini = new GoogleGeminiLiveModel('gemini', apiKey: 'test', inputSampleRate: 8_000, outputSampleRate: 24_000);
        $realtime = new OpenAIRealtimeModel(apiKey: 'test', params: [
            'audio' => ['input' => ['format' => ['type' => 'audio/pcmu', 'rate' => 8_000]]],
        ]);
        $live = new OpenAILiveModel('openai-live', new OpenAILiveDelegationConfig('delegate'), apiKey: 'test', sampleRate: 16_000);
        $nova = new BedrockNovaSonicModel(region: 'us-east-1', outputSampleRate: 24_000, transport: $this->createStub(JsonTransport::class));
        self::assertEquals(AudioConfiguration::pcm(8_000, 24_000), $gemini->audioConfiguration());
        self::assertSame('audio/pcmu', $realtime->audioConfiguration()->input->format);
        self::assertSame(8_000, $realtime->audioConfiguration()->input->sampleRate);
        self::assertSame(24_000, $realtime->audioConfiguration()->output->sampleRate);
        self::assertEquals(AudioConfiguration::pcm(16_000, 16_000), $live->audioConfiguration());
        self::assertEquals(AudioConfiguration::pcm(16_000, 24_000), $nova->audioConfiguration());
    }

    public function testDeviceAudioRequiresAnAudioCapableModel(): void
    {
        $device = $this->createMock(AudioDevice::class);
        $device->expects(self::never())->method('start');
        $input = (new AudioIO(device: $device))->input();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('audio-capable Bidi model');
        $input->start(new BidiAgent($this->createStub(BidiModel::class)));
    }
}
