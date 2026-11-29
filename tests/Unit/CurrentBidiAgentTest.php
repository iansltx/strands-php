<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use PHPUnit\Framework\TestCase;
use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\IO\InputStream;
use Strands\Bidi\IO\OutputStream;
use Strands\Bidi\Models\BidiModel;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiAudioDeltaEvent;
use Strands\Bidi\Types\BidiConnectionStartEvent;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Bidi\Types\BidiReasoningDeltaEvent;
use Strands\Bidi\Types\BidiReasoningStartEvent;
use Strands\Bidi\Types\BidiToolUseBlocksEvent;
use Strands\Bidi\Types\BidiTranscriptDeltaEvent;
use Strands\Bidi\Types\BidiTranscriptStartEvent;
use Strands\Bidi\Types\BidiTranscriptStopEvent;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Runtime\AggregateException;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class CurrentBidiAgentTest extends TestCase
{
    public function testAudioAndUserInputProgressWhileParallelToolsAreWaiting(): void
    {
        $connection = new DeferredFuture();
        $inputSent = new DeferredFuture();
        $toolsStarted = new DeferredFuture();
        $releaseTools = new DeferredFuture();
        $resultsSent = new DeferredFuture();
        $model = new class ($inputSent, $toolsStarted, $resultsSent) implements BidiModel {
            /** @var list<BidiMessage|AudioDelta> */
            public array $inputs = [];
            public int $stopCalls = 0;

            /**
             * @param DeferredFuture<null> $inputSent
             * @param DeferredFuture<null> $toolsStarted
             * @param DeferredFuture<null> $resultsSent
             */
            public function __construct(
                private readonly DeferredFuture $inputSent,
                private readonly DeferredFuture $toolsStarted,
                private readonly DeferredFuture $resultsSent,
            ) {
            }

            public function modelId(): string
            {
                return 'scripted-bidi';
            }

            public function start(?string $systemPrompt = null, array $tools = [], array $messages = [], ?Cancellation $cancellation = null): void
            {
            }

            public function send(BidiMessage|AudioDelta $content): void
            {
                $this->inputs[] = $content;
                if ($content instanceof BidiMessage && ($content->content[0] ?? null) instanceof ToolResultBlock) {
                    $this->resultsSent->complete(null);
                } else {
                    $this->inputSent->complete(null);
                }
            }

            public function receive(?Cancellation $cancellation = null): iterable
            {
                yield new BidiConnectionStartEvent('test-connection', $this->modelId());
                $this->inputSent->getFuture()->await($cancellation);
                yield new BidiTranscriptStartEvent('assistant', 'transcript');
                yield new BidiTranscriptDeltaEvent('Checking.', 'assistant', 'transcript');
                yield new BidiTranscriptStopEvent('assistant', 'transcript');
                yield new BidiReasoningStartEvent('reasoning');
                yield new BidiReasoningDeltaEvent('partial', 'reasoning');
                yield new BidiToolUseBlocksEvent([
                    new ToolUseBlock('verify', 'first', ['label' => 'first']),
                    new ToolUseBlock('verify', 'second', ['label' => 'second']),
                ]);
                $this->toolsStarted->getFuture()->await($cancellation);
                yield new BidiAudioDeltaEvent('AAE=', 'pcm', 24000, 1, 'audio');
                $this->resultsSent->getFuture()->await($cancellation);
            }

            public function stop(): void
            {
                $this->stopCalls++;
            }
        };

        $input = new class ($connection) implements InputStream {
            public bool $sent = false;
            public bool $stopped = false;

            /** @param DeferredFuture<null> $connection */
            public function __construct(private readonly DeferredFuture $connection)
            {
            }

            public function start(BidiAgent $agent): void
            {
            }

            public function read(Cancellation $cancellation): ?string
            {
                if ($this->sent) {
                    new DeferredFuture()->getFuture()->await($cancellation);
                    return null;
                }
                $this->connection->getFuture()->await($cancellation);
                $this->sent = true;

                return 'Review the report.';
            }

            public function stop(): void
            {
                $this->stopped = true;
            }
        };

        $output = new class ($connection, $releaseTools) implements OutputStream {
            /** @var list<string> */
            public array $events = [];
            public bool $stopped = false;

            /**
             * @param DeferredFuture<null> $connection
             * @param DeferredFuture<null> $releaseTools
             */
            public function __construct(private readonly DeferredFuture $connection, private readonly DeferredFuture $releaseTools)
            {
            }

            public function start(BidiAgent $agent): void
            {
            }

            public function write(BidiOutputEvent $event, Cancellation $cancellation): void
            {
                $this->events[] = $event->type();
                if ($event instanceof BidiConnectionStartEvent) {
                    $this->connection->complete(null);
                } elseif ($event instanceof BidiAudioDeltaEvent) {
                    $this->releaseTools->complete(null);
                }
            }

            public function stop(): void
            {
                $this->stopped = true;
            }
        };

        $running = 0;
        $verify = new FunctionTool('verify', 'Verify a report section.', ['type' => 'object'], static function (
            array $input,
            ToolContext $context,
        ) use (
            &$running,
            $toolsStarted,
            $releaseTools,
        ): string {
            $running++;
            if ($running === 2) {
                $toolsStarted->complete(null);
            }
            $releaseTools->getFuture()->await(new TimeoutCancellation(2));
            $context->agent->appState->set((string) $input['label'], $context->invocationState->get('tenant'));

            return 'verified';
        });
        $agent = new BidiAgent($model, tools: [$verify], toolConcurrency: 2);
        $agent->run([$input], [$output], ['tenant' => 'test'], new TimeoutCancellation(3));

        self::assertSame(1, $model->stopCalls);
        self::assertTrue($input->stopped);
        self::assertTrue($output->stopped);
        self::assertFalse($agent->isStarted());
        self::assertSame(['first' => 'test', 'second' => 'test'], $agent->appState->all());
        self::assertCount(2, $model->inputs);
        self::assertInstanceOf(BidiMessage::class, $model->inputs[1]);
        self::assertSame(['first', 'second'], array_column($model->inputs[1]->content, 'toolUseId'));
        self::assertSame([
            'bidi_connection_start', 'bidi_transcript_start', 'bidi_transcript_delta', 'bidi_transcript_stop', 'bidi_transcript_block',
            'bidi_reasoning_start', 'bidi_reasoning_delta', 'bidi_tool_use_blocks', 'bidi_audio_delta', 'tool_result_message',
        ], $output->events);
        $messages = $agent->messages();
        self::assertSame('Review the report.', $messages[0]->text());
        self::assertSame('Checking.', $messages[1]->text());
        self::assertSame('complete', $messages[1]->metadata['custom']['bidi']['status'] ?? null);
        self::assertInstanceOf(ReasoningBlock::class, $messages[2]->content[0]);
        self::assertSame('partial', $messages[2]->content[0]->text);
        self::assertSame('incomplete', $messages[2]->metadata['custom']['bidi']['status'] ?? null);
    }

    public function testOutputFailureStillClosesTheProviderAndReportsCleanupErrors(): void
    {
        $model = $this->createMock(BidiModel::class);
        $model->expects(self::once())->method('start');
        $model->expects(self::once())->method('stop');
        $model->method('receive')->willReturn([new BidiConnectionStartEvent('socket', 'scripted')]);
        $writeError = new \RuntimeException('Write failed');
        $closeError = new \RuntimeException('Close failed');
        $output = $this->createMock(OutputStream::class);
        $output->expects(self::once())->method('start');
        $output->expects(self::once())->method('write')->willThrowException($writeError);
        $output->expects(self::once())->method('stop')->willThrowException($closeError);
        $agent = new BidiAgent($model);

        try {
            $agent->run([], [$output]);
            self::fail('Expected output and cleanup errors.');
        } catch (AggregateException $error) {
            self::assertSame([$writeError, $closeError], $error->errors);
        }
        self::assertFalse($agent->isStarted());
    }
}
