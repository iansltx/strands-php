<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\LocalAgent;
use Strands\Agent\Snapshot;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiEventFactory;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiUsageEvent;
use Strands\Exceptions\ConcurrentInvocationException;
use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Experimental\Bidi\Models\ReplayBidiModel;
use Strands\Experimental\Bidi\Types\BidiToolUseStreamEvent;
use Strands\Experimental\Bidi\Types\BidiTranscriptStreamEvent;
use Strands\Experimental\Bidi\Types\BidiUsageEvent as LegacyUsageEvent;
use Strands\Messages\ImageBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Sandbox\Sandbox;
use Strands\Support\Json;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class CurrentBidiLocalAgentTest extends TestCase
{
    public function testLiveToolReceivesTheLocalAgentStateSandboxAndCancellation(): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $sandbox->expects(self::exactly(2))->method('readText')->with('/workspace/report')->willReturn('ready');
        $owners = [];
        $signals = [];
        $tool = new FunctionTool('read-report', 'Read the report.', ['type' => 'object'], static function (
            array $input,
            ToolContext $context,
        ) use (
            &$owners,
            &$signals,
        ): string {
            $owners[] = $context->agent;
            $signals[] = $context->cancellationSignal;
            $text = $context->agent->sandbox()->readText('/workspace/report');
            $context->agent->appState->set('report', $text);

            return $text;
        });
        $model = new ReplayBidiModel([
            new BidiTranscriptStreamEvent([], 'confirm', 'user', true),
            new BidiToolUseStreamEvent(new ToolUseBlock('read-report', 'request', [])),
            new LegacyUsageEvent(3, 4, 8, cacheReadInputTokens: 1),
        ]);
        $agent = new BidiAgent($model, tools: [$tool], systemPrompt: [new TextBlock('instructions')], sandbox: $sandbox);
        self::assertInstanceOf(LocalAgent::class, $agent);
        self::assertSame('ready', $agent->callTool('read_report', record: true));
        $agent->state['tag'] = 'legacy';
        self::assertSame('legacy', $agent->appState->get('tag'));
        $agent->start();
        self::assertSame('instructions', $model->lastSystemPrompt);
        $signal = $agent->currentCancellationSignal();
        iterator_to_array($agent->receive(), false);
        $agent->stop();

        self::assertSame([$agent, $agent], $owners);
        self::assertSame([null, $signal], $signals);
        self::assertTrue($signal->isCancelled());
        self::assertSame(['report' => 'ready', 'tag' => 'legacy'], $agent->state);
        self::assertSame(8, $agent->eventLoopMetrics()->accumulatedUsage->totalTokens());
        self::assertSame(['kind' => 'transcript', 'status' => 'complete'], $agent->messages()[2]->metadata['custom']['bidi'] ?? null);
        self::assertSame(['kind' => 'tool_result'], $agent->messages()[4]->metadata['custom']['bidi'] ?? null);

        $restored = new BidiAgent(new ReplayBidiModel([]));
        $restored->loadSnapshot(Snapshot::fromArray(Json::decodeObject(Json::encode($agent->takeSnapshot()))));
        self::assertSame('ready', $restored->appState->get('report'));
        self::assertCount(5, $restored->messages());
        $restored->start();
        $this->expectException(ConcurrentInvocationException::class);
        $restored->loadSnapshot($agent->takeSnapshot());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function wireEvents(): iterable
    {
        yield 'connection' => [['type' => 'bidi_connection_start', 'connection_id' => 'one', 'model' => 'realtime']];
        yield 'warning' => [['type' => 'bidi_connection_warning', 'time_left_s' => 1.5]];
        yield 'restart' => [['type' => 'bidi_connection_restart', 'reason' => 'scheduled', 'timeout_error' => null, 'turn_interrupted' => false]];
        yield 'barge-in' => [['type' => 'bidi_barge_in']];
        yield 'response' => [['type' => 'bidi_response_stop', 'response_id' => 'turn']];
        yield 'audio' => [[
            'type' => 'bidi_audio_delta', 'audio' => 'YQ==', 'format' => 'pcm', 'sample_rate' => 24000, 'channels' => 1, 'content_id' => 'audio',
        ]];
        yield 'transcript' => [['type' => 'bidi_transcript_delta', 'delta' => 'hello', 'role' => 'user', 'content_id' => 'transcript']];
        yield 'text' => [['type' => 'bidi_text_block', 'text' => 'done', 'content_id' => 'text']];
        yield 'reasoning' => [['type' => 'bidi_reasoning_start', 'content_id' => 'thought']];
        yield 'tool batch' => [['type' => 'bidi_tool_use_blocks', 'tool_uses' => [['name' => 'lookup', 'toolUseId' => 'call', 'input' => []]]]];
        yield 'usage' => [['type' => 'bidi_usage', 'input_tokens' => 3, 'output_tokens' => 4, 'total_tokens' => 8, 'input_token_details' => ['cache_read' => 1]]];
    }

    /** @param array<string, mixed> $wire */
    #[DataProvider('wireEvents')]
    public function testCurrentBidiEventsRoundTrip(array $wire): void
    {
        $event = BidiEventFactory::fromArray($wire);
        self::assertSame($wire, Json::decodeObject(Json::encode($event)));
        if ($event instanceof BidiUsageEvent) {
            self::assertSame(8, $event->normalizedUsage()->totalTokens());
            self::assertSame(1, $event->normalizedUsage()->cacheReadInputTokens);
        }
    }

    public function testBidiInputBlocksCarryOrderedTextImagesAndAudioSamples(): void
    {
        $message = new BidiMessage([new TextBlock('describe'), new ImageBlock('png', ['bytes' => 'eA=='])]);
        $audio = new AudioDelta('pcm', ['bytes' => "\x01\x00"]);

        self::assertSame($message->toArray(), BidiMessage::fromArray($message->toArray())->toArray());
        self::assertSame($audio->source, AudioDelta::fromArray($audio->toArray())->source);
        $this->expectException(\InvalidArgumentException::class);
        new AudioDelta('pcm', []);
    }
}
