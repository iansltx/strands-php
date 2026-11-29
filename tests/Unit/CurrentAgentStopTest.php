<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\AgentEvent;
use Strands\Agent\AgentResult;
use Strands\Agent\CancellationToken;
use Strands\Agent\ConcurrentInvocationMode;
use Strands\Agent\InvokeOptions;
use Strands\Agent\SequentialToolExecutor;
use Strands\Agent\StateStore;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\AfterToolsEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Hooks\BeforeToolsEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Middleware\ExecuteToolContext;
use Strands\Middleware\MiddlewareStages;
use Strands\Models\Model;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\MultiAgent\ExecutionSupport;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\Telemetry\InMemoryMeter;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\SpanRecord;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\StructuredOutputTool;
use Strands\Tools\ToolContext;
use Strands\VendedTools\StopTool;

/** Current Python cancel/stop behavior at 823eabffa, including cooperative versus signal cancellation. */
final class CurrentAgentStopTest extends TestCase
{
    public function testDefaultAndCustomStopSpecifications(): void
    {
        $tool = new StopTool();
        self::assertSame('stop', $tool->name());
        self::assertSame(4096, StopTool::DEFAULT_MAX_MESSAGE_LENGTH);
        self::assertSame(StopTool::DEFAULT_STOP_DESCRIPTION, $tool->description());
        self::assertSame(['string', 'null'], $tool->spec()->inputSchema['properties']['message']['type']);
        self::assertNull($tool->spec()->inputSchema['properties']['message']['default']);
        self::assertNotContains('message', $tool->spec()->inputSchema['required'] ?? []);
        $custom = new StopTool(name: 'finish', description: 'Finish the task.');
        self::assertSame('finish', $custom->name());
        self::assertSame('Finish the task.', $custom->description());
    }

    /** @return iterable<string, array{array<string, mixed>, string, int}> */
    public static function validStopMessages(): iterable
    {
        yield 'omitted' => [[], StopTool::DEFAULT_MESSAGE, 4096];
        yield 'null' => [['message' => null], StopTool::DEFAULT_MESSAGE, 4096];
        yield 'empty' => [['message' => ''], StopTool::DEFAULT_MESSAGE, 4096];
        yield 'default bypasses a tiny cap' => [['message' => ''], StopTool::DEFAULT_MESSAGE, 1];
        yield 'whitespace is retained' => [['message' => '  '], '  ', 2];
        yield 'default cap is inclusive' => [['message' => str_repeat('x', 4096)], str_repeat('x', 4096), 4096];
        yield 'Unicode counts characters' => [['message' => '好🙂'], '好🙂', 2];
        yield 'custom cap can be larger' => [['message' => str_repeat('x', 8000)], str_repeat('x', 8000), 10_000];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('validStopMessages')]
    public function testStopReturnsItsFinalMessageWithoutMutatingStateOrSettingSignal(
        array $input,
        string $expected,
        int $cap,
    ): void {
        $model = new ScriptedModel([Events::text('fresh')]);
        $agent = new Agent(new AgentConfig($model));
        $state = new StateStore(['keep' => ['nested' => true]]);
        $tool = new StopTool($cap);
        $stream = $tool->stream(new ToolContext(new ToolUseBlock('stop', 'direct', $input), $agent, $state));
        iterator_to_array($stream);
        self::assertSame('success', $stream->getReturn()->status);
        self::assertSame($expected, $stream->getReturn()->content[0]->toArray()['text']);
        self::assertSame(['keep' => ['nested' => true]], $state->all());
        self::assertFalse($agent->isCancelled());
        // A direct stop call leaves deferred state outside an invocation; entry must discard it.
        $next = $agent->invoke('next');
        self::assertSame(StopReason::EndTurn, $next->stopReason);
        self::assertSame('fresh', $next->text());
        self::assertFalse($next->cancelSignalSet);
    }

    /** @return iterable<string, array{mixed, class-string<\Throwable>}> */
    public static function invalidCaps(): iterable
    {
        yield 'zero' => [0, \InvalidArgumentException::class];
        yield 'negative' => [-1, \InvalidArgumentException::class];
        yield 'bool' => [true, \TypeError::class];
        yield 'float' => [2.0, \TypeError::class];
        yield 'string' => ['2', \TypeError::class];
    }

    /** @param class-string<\Throwable> $exception */
    #[DataProvider('invalidCaps')]
    public function testStopRequiresAPositiveTypedIntegerCap(mixed $cap, string $exception): void
    {
        $this->expectException($exception);
        new StopTool($cap);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidMessages(): iterable
    {
        yield 'number' => [123];
        yield 'bool' => [false];
        yield 'array' => [[]];
        yield 'too many characters' => [str_repeat('x', 4097)];
        yield 'too many Unicode characters' => [str_repeat('🙂', 4097)];
    }

    #[DataProvider('invalidMessages')]
    public function testInvalidStopInputDoesNotCancel(mixed $message): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('next')]), tools: [new StopTool()]));
        $result = $agent->callToolResult('stop', ['message' => $message]);
        self::assertSame('error', $result->status);
        self::assertFalse($agent->isCancelled());
        if (is_string($message)) {
            self::assertSame(
                'Error: `message` length exceeds the maximum of 4096 characters',
                $result->content[0]->toArray()['text'],
            );
        }
        self::assertSame(StopReason::EndTurn, $agent->invoke('go')->stopReason);
    }

    public function testDeferredStopFinishesSiblingsAndAppendsMessageAfterTheBatchHooks(): void
    {
        $model = new ScriptedModel([self::batch(
            ['stop', 'stop-1', '{"message":"all done"}'],
            ['save', 'save-1', '{}'],
        ), Events::text('fresh')]);
        $calls = 0;
        $save = FunctionTool::fromCallable(static function (ToolContext $context) use (&$calls): string {
            $calls++;
            self::assertFalse($context->agent->isCancelled());
            self::assertNotNull($context->cancellationSignal);
            self::assertFalse($context->cancellationSignal->isCancelled());
            return 'saved';
        }, 'save');
        $agent = new Agent(new AgentConfig($model, tools: [new StopTool(), $save]));
        $batchObserved = false;
        $agent->addHook(AfterToolsEvent::class, static function (object $event) use (&$batchObserved): void {
            self::assertInstanceOf(AfterToolsEvent::class, $event);
            $batchObserved = true;
            self::assertCount(2, $event->message->content);
            self::assertCount(2, $event->agent->messages());
            self::assertFalse($event->agent->isCancelled());
        });

        $result = $agent->invoke('work', new InvokeOptions(invocationState: ['keep' => 1]));

        self::assertTrue($batchObserved);
        self::assertSame(1, $calls);
        self::assertSame(1, $model->calls);
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertFalse($result->cancelSignalSet);
        self::assertFalse($result->toArray()['cancelSignalSet']);
        self::assertSame(MultiAgentStatus::Completed, ExecutionSupport::resultStatus($result));
        self::assertSame(['keep' => 1], $result->invocationState);
        self::assertSame('all done', $result->text());
        self::assertSame([Role::User, Role::Assistant, Role::User, Role::Assistant], array_column($result->messages, 'role'));
        self::assertSame($result->messages[3], $result->lastMessage);
        self::assertSame(['success', 'success'], array_column($result->messages[2]->content, 'status'));
        self::assertSame('all done', $result->messages[2]->content[0]->toArray()['toolResult']['content'][0]['text']);
        self::assertSame('fresh', $agent->invoke('again')->text());
    }

    public function testDeferredCancellationWithoutMessageReturnsTheModelsToolUseMessage(): void
    {
        $finish = FunctionTool::fromCallable(static function (ToolContext $context): string {
            $context->agent->cancel(afterCurrentTools: true);
            return 'ok';
        }, 'finish');
        $model = new ScriptedModel([Events::toolUse('finish', 'one', '{}')]);
        $agent = new Agent(new AgentConfig($model, tools: [$finish]));
        $result = $agent->invoke('go');
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertFalse($result->cancelSignalSet);
        self::assertSame($result->messages[1], $result->lastMessage);
        self::assertCount(1, $result->lastMessage->toolUses());
        self::assertInstanceOf(ToolResultBlock::class, $result->messages[2]->content[0]);
        self::assertCount(3, $result->messages);
    }

    public function testDeferredCancellationOnPlainTextIsANoOpAndDoesNotLeakIntoTheNextInvocation(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('natural'), Events::text('next')])));
        $agent->addHook(BeforeModelCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(BeforeModelCallEvent::class, $event);
            $event->agent->cancel(message: 'unused', afterCurrentTools: true);
            self::assertFalse($event->agent->isCancelled());
        });
        $result = $agent->invoke('go');
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame('natural', $result->text());
        self::assertFalse($result->cancelSignalSet);
        self::assertSame('next', $agent->invoke('again')->text());
    }

    public function testLastNonNullCancellationMessageWinsAcrossSiblingTools(): void
    {
        $finish = FunctionTool::fromCallable(static function (ToolContext $context, string $message): string {
            $context->agent->cancel(message: $message, afterCurrentTools: true);
            $context->agent->cancel(afterCurrentTools: true);
            return $message;
        }, 'finish');
        $agent = new Agent(new AgentConfig(new ScriptedModel([self::batch(
            ['finish', 'one', '{"message":"first"}'],
            ['finish', 'two', '{"message":"second"}'],
        )]), tools: [$finish], toolExecutor: new SequentialToolExecutor()));
        $result = $agent->invoke('go');
        self::assertSame('second', $result->text());
        self::assertFalse($result->cancelSignalSet);
        self::assertSame(['success', 'success'], array_column($result->messages[2]->content, 'status'));
    }

    public function testImmediateCancellationEscalatesADeferredStopAndCannotBeRetried(): void
    {
        $calls = 0;
        $abort = FunctionTool::fromCallable(static function (ToolContext $context) use (&$calls): string {
            $calls++;
            $context->agent->cancel();
            self::assertTrue($context->cancellationSignal?->isCancelled());
            return 'aborted';
        }, 'abort');
        $agent = new Agent(new AgentConfig(new ScriptedModel([self::batch(
            ['stop', 'one', '{"message":"cooperative message"}'],
            ['abort', 'two', '{}'],
            ['abort', 'three', '{}'],
        )]), tools: [new StopTool(), $abort], toolExecutor: new SequentialToolExecutor()));
        $agent->addHook(AfterToolCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(AfterToolCallEvent::class, $event);
            $event->retry = $event->toolUse->name === 'abort';
        });
        $result = $agent->invoke('go');
        self::assertSame(1, $calls);
        self::assertSame('cooperative message', $result->text());
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertTrue($result->cancelSignalSet);
        self::assertSame(['success', 'success', 'error'], array_column($result->messages[2]->content, 'status'));
        self::assertSame(MultiAgentStatus::Failed, ExecutionSupport::resultStatus($result));
        self::assertFalse($agent->isCancelled());
    }

    public function testModelCancellationReplacesTheMessageOnlyAfterHooksAndBypassesStructuredValidation(): void
    {
        $model = new ScriptedModel([Events::text('real model output', StopReason::Cancelled)]);
        $agent = new Agent(new AgentConfig($model));
        $observed = null;
        $agent->addHook(AfterModelCallEvent::class, static function (object $event) use (&$observed): void {
            self::assertInstanceOf(AfterModelCallEvent::class, $event);
            $observed = $event->message;
            self::assertSame('real model output', $observed?->text());
            $event->agent->cancel(message: 'replacement');
        });
        $cleanupSignal = null;
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$cleanupSignal): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            $cleanupSignal = $event->agent->isCancelled();
        });
        $result = $agent->invoke('go', new InvokeOptions(structuredOutputSchema: ['type' => 'object']));
        self::assertSame('real model output', $observed?->text());
        self::assertNotSame($observed, $result->lastMessage);
        self::assertSame('replacement', $result->text());
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertTrue($result->cancelSignalSet);
        self::assertTrue($cleanupSignal);
        self::assertFalse($agent->isCancelled());
        self::assertNull($agent->currentCancellationSignal());
        self::assertSame(1, $model->calls);
    }

    public function testImmediateCancelAfterModelSkipsAllToolsAndAppendsItsMessage(): void
    {
        $model = new ScriptedModel([Events::toolUse('never', 'one', '{}')]);
        $agent = new Agent(new AgentConfig($model, tools: [FunctionTool::fromCallable(static function (): void {
            self::fail('Cancelled tool must not run.');
        }, 'never')]));
        $agent->addHook(AfterModelCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(AfterModelCallEvent::class, $event);
            self::assertCount(1, $event->message?->toolUses() ?? []);
            $event->agent->cancel(message: 'aborted');
        });
        $result = $agent->invoke('go');
        self::assertTrue($result->cancelSignalSet);
        self::assertSame('aborted', $result->text());
        self::assertSame('error', $result->messages[2]->content[0]->toArray()['toolResult']['status']);
        self::assertSame(4, count($result->messages));
        self::assertSame(1, $model->calls);
    }

    public function testIdleImmediateCancelIsRetainedButAllStateResetsAfterInvocation(): void
    {
        $model = new ScriptedModel([Events::text('reusable')]);
        $agent = new Agent(new AgentConfig($model));
        $agent->cancel(message: 'shutting down');
        $agent->cancel();
        self::assertTrue($agent->isCancelled());
        $result = $agent->invoke('go');
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertSame('shutting down', $result->text());
        self::assertTrue($result->cancelSignalSet);
        self::assertSame(0, $model->calls);
        self::assertFalse($agent->isCancelled());
        self::assertSame('reusable', $agent->invoke('again')->text());
    }

    /** @return iterable<string, array{bool}> */
    public static function streamingCancellationModes(): iterable
    {
        yield 'remaining chunks' => [false];
        yield 'provider aborts without messageStop' => [true];
    }

    #[DataProvider('streamingCancellationModes')]
    public function testStreamingCancellationDiscardsIncompleteOutputAndStillRunsModelHooks(bool $abort): void
    {
        $token = new CancellationToken();
        $model = new class ($token, $abort) extends Model {
            public bool $closed = false;

            public function __construct(private CancellationToken $token, private bool $abort)
            {
                parent::__construct();
            }

            /**
             * @param list<Message> $messages
             * @return iterable<ModelStreamEvent>
             */
            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                try {
                    foreach (Events::text('partial') as $event) {
                        yield $event;
                        if ($event instanceof ModelContentBlockDeltaEvent) {
                            $this->token->cancel();
                            if ($this->abort) {
                                return;
                            }
                        }
                    }
                } finally {
                    $this->closed = true;
                }
            }
        };
        $agent = new Agent(new AgentConfig($model));
        $afterModelCalls = 0;
        $agent->addHook(AfterModelCallEvent::class, static function (object $event) use (&$afterModelCalls, $model): void {
            self::assertInstanceOf(AfterModelCallEvent::class, $event);
            $afterModelCalls++;
            self::assertTrue($model->closed);
            self::assertSame(StopReason::Cancelled, $event->stopReason);
            self::assertSame('Cancelled by user', $event->message?->text());
            $event->agent->cancel(message: 'stream stopped');
        });
        $result = $agent->invoke('go', new InvokeOptions(cancellationSignal: $token));
        self::assertSame(1, $afterModelCalls);
        self::assertSame('stream stopped', $result->text());
        self::assertTrue($result->cancelSignalSet);
        self::assertTrue($token->isCancelled());
        self::assertFalse($agent->isCancelled());
        self::assertCount(2, $result->messages);
    }

    public function testCancelledStreamingDoesNotPublishSyntheticProviderChunks(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('partial')])));
        $stream = $agent->stream('go');
        $texts = [];
        foreach ($stream as $event) {
            if ($event instanceof ModelContentBlockDeltaEvent) {
                $texts[] = $event->delta['text'] ?? '';
                $agent->cancel(message: 'finished');
            }
        }
        self::assertSame(['partial'], $texts);
        self::assertSame('finished', $stream->getReturn()->text());
        self::assertTrue($stream->getReturn()->cancelSignalSet);
    }

    public function testCancellationDiscardsAMalformedCompletedToolBlock(): void
    {
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::toolUse('work', 'one', '{')]),
            retryStrategy: null,
        ));
        $stream = $agent->stream('go');
        foreach ($stream as $event) {
            if ($event instanceof \Strands\Models\ModelContentBlockStopEvent) {
                $agent->cancel(message: 'discarded');
            }
        }
        self::assertSame(StopReason::Cancelled, $stream->getReturn()->stopReason);
        self::assertSame('discarded', $stream->getReturn()->text());
        self::assertSame([], $stream->getReturn()->lastMessage->toolUses());
    }

    public function testCancellationStateResetsWhenCleanupThrows(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('fresh')])));
        $fail = true;
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$fail): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            if ($fail) {
                $fail = false;
                throw new \RuntimeException('cleanup failed');
            }
        });
        $agent->cancel(message: 'old cancellation');
        try {
            $agent->invoke('go');
            self::fail('Expected cleanup failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('cleanup failed', $error->getMessage());
        }
        self::assertFalse($agent->isCancelled());
        self::assertNull($agent->currentCancellationSignal());
        self::assertSame('fresh', $agent->invoke('again')->text());
    }

    public function testCancellationStateResetsWhenAStreamIsAbandoned(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('fresh')])));
        $stream = $agent->stream('go');
        $stream->current();
        $agent->cancel(message: 'old cancellation');
        unset($stream);
        self::assertFalse($agent->isCancelled());
        self::assertNull($agent->currentCancellationSignal());
        self::assertSame('fresh', $agent->invoke('again')->text());
    }

    /** @return iterable<string, array{bool}> */
    public static function outerCancellationModes(): iterable
    {
        yield 'outer deferred, inner immediate' => [false];
        yield 'outer immediate, inner deferred' => [true];
    }

    #[DataProvider('outerCancellationModes')]
    public function testUnsafeReentryRestoresTheOuterSignalMessageAndDeferredFlag(bool $immediate): void
    {
        $inner = null;
        $siblingCalls = 0;
        $nested = FunctionTool::fromCallable(static function (ToolContext $context) use (&$inner, $immediate): string {
            self::assertInstanceOf(Agent::class, $context->agent);
            $context->agent->cancel(message: 'outer stopped', afterCurrentTools: !$immediate);
            $outerSignal = $context->cancellationSignal;
            $inner = $context->agent->invoke('inner');
            self::assertSame($outerSignal, $context->agent->currentCancellationSignal());
            self::assertSame($immediate, $context->agent->isCancelled());
            return 'nested';
        }, 'nested');
        $sibling = FunctionTool::fromCallable(static function () use (&$siblingCalls): string {
            $siblingCalls++;
            return 'saved';
        }, 'sibling');
        $model = new ScriptedModel([self::batch(['nested', 'one', '{}'], ['sibling', 'two', '{}']), Events::text('inner answer')]);
        $agent = new Agent(new AgentConfig(
            $model,
            tools: [$nested, $sibling],
            concurrentInvocationMode: ConcurrentInvocationMode::UnsafeReentrant,
        ));
        $agent->addHook(BeforeModelCallEvent::class, static function (object $event) use ($immediate): void {
            self::assertInstanceOf(BeforeModelCallEvent::class, $event);
            if ($event->messages[count($event->messages) - 1]->text() === 'inner') {
                $event->agent->cancel(message: 'inner stopped', afterCurrentTools: $immediate);
            }
        });
        $result = $agent->invoke('outer');
        self::assertInstanceOf(AgentResult::class, $inner);
        self::assertSame(!$immediate, $inner->cancelSignalSet);
        self::assertSame($immediate ? StopReason::EndTurn : StopReason::Cancelled, $inner->stopReason);
        self::assertSame('outer stopped', $result->text());
        self::assertSame($immediate, $result->cancelSignalSet);
        self::assertSame($immediate ? 0 : 1, $siblingCalls);
        self::assertFalse($agent->isCancelled());
    }

    public function testCancelWinsOverStructuredToolCompletionAndKeepsTheStructuredValue(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse(StructuredOutputTool::NAME, 'one', '{"ok":true}'),
        ])));
        $agent->addHook(AfterToolCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(AfterToolCallEvent::class, $event);
            $event->agent->cancel(message: 'structured work done', afterCurrentTools: true);
        });
        $result = $agent->invoke('go', new InvokeOptions(structuredOutputSchema: ['type' => 'object']));
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertSame('structured work done', $result->text());
        self::assertSame(['ok' => true], $result->structuredOutput);
        self::assertFalse($result->cancelSignalSet);
        self::assertCount(4, $result->messages);
    }

    public function testCancellationWithMessageDuringResumeKeepsPendingToolsResumable(): void
    {
        $runs = 0;
        $work = FunctionTool::fromCallable(static function () use (&$runs): string {
            $runs++;
            return 'worked';
        }, 'work');
        $agent = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse('work', 'one', '{}'), Events::text('done'),
        ]), tools: [$work]));
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(BeforeToolCallEvent::class, $event);
            if ($event->agent->interrupts() === []) {
                throw new InterruptException(new Interrupt('approval', 'approval'));
            }
        });
        self::assertTrue($agent->invoke('go')->isInterrupted());
        $cancel = true;
        $agent->addHook(BeforeToolsEvent::class, static function (object $event) use (&$cancel): void {
            self::assertInstanceOf(BeforeToolsEvent::class, $event);
            if ($cancel) {
                $cancel = false;
                $event->agent->cancel(message: 'paused cancellation');
            }
        });
        $result = $agent->resume(['approval' => true]);
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertSame('paused cancellation', $result->text());
        self::assertTrue($result->cancelSignalSet);
        self::assertTrue($agent->isInterrupted());
        self::assertFalse($agent->isCancelled());
        self::assertSame(0, $runs);
        self::assertSame('done', $agent->resume(['approval' => true])->text());
        self::assertSame(1, $runs);
        self::assertFalse($agent->isInterrupted());
    }

    #[DataProvider('outerCancellationModes')]
    public function testChildToolClassifiesCapturedSignalRatherThanTheClearedAgentFlag(bool $immediate): void
    {
        $child = new Agent(new AgentConfig(new ScriptedModel([Events::toolUse('stop', 'one', '{}')]), tools: [new StopTool()]));
        if ($immediate) {
            $child->addHook(AfterModelCallEvent::class, static function (object $event): void {
                self::assertInstanceOf(AfterModelCallEvent::class, $event);
                $event->agent->cancel(message: 'abort');
            });
        }
        $tool = $child->asTool(name: 'child', preserveContext: false);
        $parent = new Agent(new AgentConfig(new ScriptedModel([])));
        $stream = $tool->stream(new ToolContext(
            new ToolUseBlock('child', 'parent-call', ['input' => 'go']),
            $parent,
            new StateStore(),
        ));
        iterator_to_array($stream);
        $result = $stream->getReturn();
        self::assertSame($immediate ? 'error' : 'success', $result->status);
        self::assertSame(
            $immediate ? "Agent 'child' cancelled" : StopTool::DEFAULT_MESSAGE,
            $result->content[0]->toArray()['text'],
        );
        self::assertFalse($child->isCancelled());
        self::assertSame([], $child->messages());
    }

    public function testExecutionStatusUsesTheCapturedSignalAndKeepsInterruptsDistinct(): void
    {
        $message = Message::assistant('stopped');
        self::assertSame(MultiAgentStatus::Completed, ExecutionSupport::resultStatus(
            new AgentResult($message, StopReason::Cancelled, [$message]),
        ));
        self::assertSame(MultiAgentStatus::Failed, ExecutionSupport::resultStatus(
            new AgentResult($message, StopReason::Cancelled, [$message], cancelSignalSet: true),
        ));
        self::assertSame(MultiAgentStatus::Interrupted, ExecutionSupport::resultStatus(
            new AgentResult($message, StopReason::Interrupt, [$message], cancelSignalSet: true),
        ));
    }

    /** @return iterable<string, array{string}> */
    public static function interruptStages(): iterable
    {
        yield 'before tool hook' => ['hook'];
        yield 'inside tool' => ['tool'];
        yield 'execute tool middleware' => ['middleware'];
    }

    #[DataProvider('interruptStages')]
    public function testInterruptedAttemptClosesSpanAndMetricsBeforeYieldWithoutCompletingOrRetrying(string $stage): void
    {
        $tracer = new InMemoryTracer();
        $telemetry = new Telemetry(new TelemetryConfig(), $tracer, new InMemoryMeter());
        $runs = 0;
        $tool = FunctionTool::fromCallable(static function (ToolContext $context) use ($stage, &$runs): string {
            if ($stage === 'tool') {
                $context->interrupt('approval');
            }
            $runs++;
            return 'worked';
        }, 'work');
        $agent = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse('work', 'one', '{}'), Events::text('done'),
        ]), tools: [$tool], plugins: [$telemetry->plugin()]));
        if ($stage === 'hook') {
            $agent->addHook(BeforeToolCallEvent::class, static function (object $event): void {
                self::assertInstanceOf(BeforeToolCallEvent::class, $event);
                if ($event->agent->interrupts() === []) {
                    throw new InterruptException(new Interrupt('approval', 'approval'));
                }
            });
        } elseif ($stage === 'middleware') {
            $agent->addMiddleware(MiddlewareStages::executeTool(), static function (ExecuteToolContext $context, callable $next): Generator {
                $context->interrupt('approval');
                return yield from $next($context);
            });
        }
        $interruptedAttempts = 0;
        $agent->addHook(AfterToolCallEvent::class, static function (object $event) use (&$interruptedAttempts): void {
            self::assertInstanceOf(AfterToolCallEvent::class, $event);
            if ($event->error instanceof InterruptException) {
                $interruptedAttempts++;
                self::assertSame('error', $event->result->status);
                $event->retry = true;
                self::assertSame([], $event->result->content);
            }
        });
        $stream = $agent->stream('go');
        $suspended = false;
        foreach ($stream as $event) {
            self::assertFalse($event instanceof AgentEvent && $event->type === 'toolResult');
            if ($event instanceof AgentEvent && $event->type === 'interrupt') {
                $suspended = true;
                break;
            }
        }
        self::assertTrue($suspended);
        self::assertSame(1, $interruptedAttempts);
        self::assertSame(0, $runs);
        self::assertCount(2, $agent->messages());
        $toolSpans = array_values(array_filter($tracer->spans(), static fn (SpanRecord $span): bool => $span->name === 'execute_tool'));
        self::assertCount(1, $toolSpans);
        self::assertNotNull($toolSpans[0]->endedAt);
        self::assertArrayNotHasKey('gen_ai.tool.call.result', $toolSpans[0]->attributes);
        $metrics = $agent->eventLoopMetrics();
        self::assertSame(1, $metrics->toolMetrics['work']->callCount);
        self::assertSame(0, $metrics->toolMetrics['work']->successCount);
        self::assertSame(1, $metrics->toolMetrics['work']->errorCount);
        self::assertNotNull($metrics->traces[0]->children[0]->endTime);
        self::assertNull($metrics->traces[0]->children[0]->message);
        while ($stream->valid()) {
            $stream->next();
        }
        $interrupted = $stream->getReturn();
        self::assertSame(StopReason::Interrupt, $interrupted->stopReason);
        self::assertSame('done', $agent->resume([$interrupted->interrupts[0]->id => true])->text());
        self::assertSame(1, $runs);
        self::assertSame(1, $interruptedAttempts);
    }

    /**
     * @param array{string, string, string} ...$uses
     * @return list<ModelStreamEvent>
     */
    private static function batch(array ...$uses): array
    {
        $events = [];
        foreach ($uses as $index => [$name, $id, $input]) {
            $script = Events::toolUse($name, $id, $input);
            array_push($events, ...array_slice($script, $index === 0 ? 0 : 1, $index === 0 ? 4 : 3));
        }
        $events[] = new \Strands\Models\ModelMessageStopEvent(StopReason::ToolUse);
        return $events;
    }
}
