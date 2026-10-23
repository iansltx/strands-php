<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\AgentEvent;
use Strands\Agent\AgentResult;
use Strands\Agent\CancellationToken;
use Strands\Agent\ContinuationInput;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Snapshot;
use Strands\Agent\StateStore;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Hooks\MessageAddedEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Interrupt\InterruptState;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Middleware\AgentStreamContext;
use Strands\Middleware\ExecuteToolContext;
use Strands\Middleware\InvokeModelContext;
use Strands\Middleware\MiddlewareResult;
use Strands\Middleware\MiddlewareStages;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Models\StreamResult;
use Strands\Models\StructuredOutputRequest;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolChoice;
use Strands\VendedPlugins\GoalLoop;

final class CurrentPublicMiddlewareTest extends TestCase
{
    public function testPublicRegistrationSupportsBareStageAndAllPhaseTokensInCanonicalOrder(): void
    {
        $model = new AgenticScriptedModel([Events::text('done')]);
        $agent = new Agent(new AgentConfig($model));
        $stage = MiddlewareStages::invokeModel();
        $order = [];
        foreach ([1, 2] as $index) {
            $agent->addMiddleware($stage->output(), static function (MiddlewareResult $result) use (&$order, $index): MiddlewareResult {
                $order[] = 'output-' . $index;
                self::assertInstanceOf(StreamResult::class, $result->value);
                return $result;
            });
        }
        foreach ([$stage, $stage->wrap()] as $index => $token) {
            $agent->addMiddleware($token, static function (InvokeModelContext $context, callable $next) use (&$order, $index): Generator {
                $order[] = 'wrap-before-' . $index;
                $result = yield from $next($context);
                $order[] = 'wrap-after-' . $index;
                return $result;
            });
        }
        foreach ([1, 2] as $index) {
            $agent->addMiddleware($stage->input(), static function (InvokeModelContext $context) use (&$order, $index): InvokeModelContext {
                $order[] = 'input-' . $index;
                return $context->withSystemPrompt('input-' . $index);
            });
        }

        self::assertSame('done', $agent->invoke('question')->text());
        self::assertSame([
            'input-1', 'input-2', 'wrap-before-0', 'wrap-before-1',
            'wrap-after-1', 'wrap-after-0', 'output-2', 'output-1',
        ], $order);
        self::assertSame('input-2', $model->options[0]?->systemPrompt);
    }

    public function testInvokeContextCopiesOnlyNamedFieldsAndHonorsExplicitNullAndZero(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([])));
        $tool = FunctionTool::fromCallable(static fn (): string => 'result', 'lookup');
        $request = new StructuredOutputRequest('answer', ['type' => 'object']);
        $state = new StateStore(['original' => true]);
        $context = new InvokeModelContext(
            $agent,
            [Message::user('question')],
            'original prompt',
            [$tool->spec()],
            ToolChoice::any(),
            $state,
            $agent->model(),
            projectedInputTokens: 10,
            dynamicTrailingBlocks: 2,
            structuredOutputRequest: $request,
        );
        $copy = $context->replace();
        self::assertNotSame($context, $copy);
        self::assertEquals($context, $copy);
        self::assertSame($state, $copy->invocationState);
        self::assertSame($request, $copy->structuredOutputRequest);
        self::assertSame($context->messages[0], $copy->messages[0]);
        $copy->messages[] = Message::user('copy only');
        self::assertCount(1, $context->messages);

        $cleared = $context->replace(
            systemPrompt: null,
            toolChoice: null,
            projectedInputTokens: null,
            dynamicTrailingBlocks: 0,
            structuredOutputRequest: null,
        );
        self::assertNull($cleared->systemPrompt);
        self::assertNull($cleared->toolChoice);
        self::assertNull($cleared->projectedInputTokens);
        self::assertNull($cleared->structuredOutputRequest);
        self::assertSame(0, $cleared->dynamicTrailingBlocks);
        self::assertSame('original prompt', $context->systemPrompt);
        self::assertSame(10, $context->projectedInputTokens);
        self::assertSame($context->messages, $cleared->messages);
        self::assertSame($context->toolSpecs, $cleared->toolSpecs);
        self::assertSame($context->model, $cleared->model);

        $replacementModel = new ScriptedModel([]);
        $replacementState = new StateStore();
        self::assertSame([], $context->withMessages([])->messages);
        self::assertNull($context->withSystemPrompt(null)->systemPrompt);
        self::assertSame([], $context->withToolSpecs([])->toolSpecs);
        self::assertNull($context->withToolChoice(null)->toolChoice);
        self::assertSame($replacementState, $context->withInvocationState($replacementState)->invocationState);
        self::assertSame($replacementModel, $context->withModel($replacementModel)->model);
        self::assertSame(0, $context->withProjectedInputTokens(0)->projectedInputTokens);
        self::assertSame(0, $context->withDynamicTrailingBlocks(0)->dynamicTrailingBlocks);
        self::assertNull($context->withStructuredOutputRequest(null)->structuredOutputRequest);
    }

    public function testToolContextCopiesRetainExecutorOwnedFieldsAndCanExplicitlyClearTheTool(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([])));
        $tool = FunctionTool::fromCallable(static fn (): string => 'result', 'lookup');
        $use = new ToolUseBlock('lookup', 't1', ['x' => 1]);
        $signal = new CancellationToken(null);
        $interrupts = new InterruptState();
        $state = new StateStore();
        $context = new ExecuteToolContext($agent, $tool, $use, $state, $signal, $interrupts);
        $copy = $context->replace();
        self::assertNotSame($context, $copy);
        self::assertEquals($context, $copy);
        self::assertSame($signal, $copy->cancelSignal);
        self::assertSame($interrupts, (new ReflectionProperty(ExecuteToolContext::class, 'interruptState'))->getValue($copy));
        self::assertNull($context->replace(tool: null)->tool);
        self::assertSame($tool, $context->tool);
        self::assertNull($context->withTool(null)->tool);

        $replacement = new ToolUseBlock('lookup', 't1', ['x' => 2]);
        $replacementState = new StateStore(['new' => true]);
        $modified = $context->replace(toolUse: $replacement, invocationState: $replacementState);
        self::assertSame($replacement, $modified->toolUse);
        self::assertSame($replacementState, $modified->invocationState);
        self::assertSame($agent, $modified->agent);
        self::assertSame($signal, $modified->cancelSignal);
        self::assertSame(['x' => 1], $context->toolUse->input);
        self::assertSame($replacement, $context->withToolUse($replacement)->toolUse);
        self::assertSame($replacementState, $context->withInvocationState($replacementState)->invocationState);
    }

    #[DataProvider('replacementModes')]
    public function testAgentStreamReceivesOnlyPassInputAndPersistsReplacements(bool $inPlace): void
    {
        $model = new AgenticScriptedModel([Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, messages: [Message::user('earlier'), Message::assistant('prior reply')]));
        $history = $agent->messages();
        $replacement = new Message(Role::User, [new TextBlock('replacement')], ['custom' => ['key' => 'value']], 'replacement-id');
        $agent->addMiddleware(MiddlewareStages::agentStream()->input(), static function (AgentStreamContext $context) use (
            $inPlace,
            $replacement,
            $history,
        ): AgentStreamContext {
            self::assertSame(['original'], self::texts($context->messages));
            self::assertSame($history, $context->agent->messages(), 'Input is not appended before the terminal.');
            if ($inPlace) {
                $context->messages[0] = $replacement;
                return $context;
            }
            return $context->withMessages([$replacement]);
        });

        $result = $agent->invoke('original');

        self::assertSame(['earlier', 'prior reply', 'replacement'], self::texts($model->inputs[0]));
        self::assertSame(['earlier', 'prior reply', 'replacement', 'done'], self::texts($agent->messages()));
        self::assertSame($replacement, $agent->messages()[2]);
        self::assertSame($history, array_slice($agent->messages(), 0, 2));
        self::assertSame('done', $result->text());
    }

    /** @return iterable<string, array{bool}> */
    public static function replacementModes(): iterable
    {
        yield 'new context' => [false];
        yield 'in-place context edit' => [true];
    }

    public function testEmptyPassInputDoesNotAppendAPhantomUserMessage(): void
    {
        $model = new AgenticScriptedModel([Events::text('done')]);
        $agent = new Agent(new AgentConfig($model));
        $agent->addMiddleware(MiddlewareStages::agentStream()->input(), static fn (AgentStreamContext $context): AgentStreamContext => $context->withMessages([]));

        $agent->invoke('discard this input');

        self::assertSame([], $model->inputs[0]);
        self::assertSame(['done'], self::texts($agent->messages()));
    }

    public function testReplacementInvocationStateReachesTheModelLoopMessagesToolsAndResult(): void
    {
        $model = new ScriptedModel([Events::toolUse('lookup', 't1', '{}'), Events::text('done')]);
        $tool = FunctionTool::fromCallable(static fn (): string => 'result', 'lookup');
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));
        $replacement = new StateStore(['replacement' => true]);
        $outerState = null;
        $agent->addHook(BeforeInvocationEvent::class, static function (object $event) use (&$outerState): void {
            self::assertInstanceOf(BeforeInvocationEvent::class, $event);
            $outerState = $event->invocationState;
        });
        $agent->addHook(BeforeModelCallEvent::class, static function (object $event) use ($replacement): void {
            self::assertInstanceOf(BeforeModelCallEvent::class, $event);
            self::assertSame($replacement, $event->invocationState);
        });
        $agent->addHook(MessageAddedEvent::class, static function (object $event) use ($replacement): void {
            self::assertInstanceOf(MessageAddedEvent::class, $event);
            self::assertSame($replacement, $event->invocationState);
        });
        $agent->addMiddleware(MiddlewareStages::agentStream()->input(), static fn (AgentStreamContext $context): AgentStreamContext => $context->withInvocationState($replacement));
        $agent->addMiddleware(MiddlewareStages::executeTool()->input(), static function (ExecuteToolContext $context) use ($replacement): ExecuteToolContext {
            self::assertSame($replacement, $context->invocationState);
            $context->invocationState->set('tool ran', true);
            return $context;
        });
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$outerState): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            self::assertSame($outerState, $event->invocationState, 'Invocation hooks are outside the transformed pass.');
        });

        $result = $agent->invoke('start', new InvokeOptions(invocationState: ['caller' => true]));

        self::assertSame(['replacement' => true, 'tool ran' => true], $result->invocationState);
        self::assertNotNull($outerState);
        self::assertSame(['caller' => true], $outerState->all());
    }

    public function testInvocationHooksSurroundTheChainWhileMessageHooksRunInsideIt(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])));
        $order = [];
        $agent->addHook(BeforeInvocationEvent::class, static function () use (&$order): void {
            $order[] = 'before invocation';
        });
        $agent->addHook(AfterInvocationEvent::class, static function () use (&$order): void {
            $order[] = 'after invocation';
        });
        $agent->addHook(MessageAddedEvent::class, static function (object $event) use (&$order): void {
            self::assertInstanceOf(MessageAddedEvent::class, $event);
            $order[] = 'message ' . $event->message->role->value;
        });
        $agent->addMiddleware(MiddlewareStages::agentStream(), static function (AgentStreamContext $context, callable $next) use (&$order): Generator {
            $order[] = 'middleware before';
            $result = yield from $next($context);
            $order[] = 'middleware after';
            return $result;
        });

        $agent->invoke('start');

        self::assertSame([
            'before invocation', 'middleware before', 'message user', 'message assistant',
            'middleware after', 'after invocation',
        ], $order);
    }

    public function testShortCircuitLeavesHistoryUntouchedAndStillFiresInvocationHooks(): void
    {
        $model = new ScriptedModel([]);
        $agent = new Agent(new AgentConfig($model, messages: [Message::user('earlier'), Message::assistant('prior')]));
        $history = $agent->messages();
        $order = [];
        $agent->addHook(BeforeInvocationEvent::class, static function () use (&$order): void {
            $order[] = 'before';
        });
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$order): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            self::assertSame('cached', $event->result?->text());
            $order[] = 'after';
        });
        $agent->addHook(MessageAddedEvent::class, static function (): void {
            self::fail('A short-circuit must append no messages.');
        });
        $agent->addMiddleware(MiddlewareStages::agentStream(), static function (AgentStreamContext $context, callable $next) use (&$order): Generator {
            $order[] = 'middleware';
            yield new AgentEvent('cache-hit');
            return self::syntheticResult($context, 'cached');
        });

        self::assertSame('cached', $agent->invoke('not appended')->text());
        self::assertSame($history, $agent->messages());
        self::assertSame(['before', 'middleware', 'after'], $order);
        self::assertSame(0, $model->calls);
    }

    public function testTrailingYieldDoesNotReplaceTheGeneratorReturnResult(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])));
        $agent->addMiddleware(MiddlewareStages::agentStream()->wrap(), static function (AgentStreamContext $context, callable $next): Generator {
            $result = yield from $next($context);
            yield new AgentEvent('trailing event');
            return $result;
        });
        $stream = $agent->stream('start');
        $events = iterator_to_array($stream, false);

        self::assertSame('done', $stream->getReturn()->text());
        self::assertInstanceOf(AgentEvent::class, $events[count($events) - 1]);
        self::assertSame('trailing event', $events[count($events) - 1]->type);
    }

    public function testHookResumeAfterAnInterruptUsesContinuationAppendSemantics(): void
    {
        $model = new AgenticScriptedModel([Events::text('first complete'), Events::text('final')]);
        $agent = new Agent(new AgentConfig($model));
        $snapshot = null;
        $paused = false;
        $passes = [];
        $agent->addHook(BeforeModelCallEvent::class, static function (object $event) use (&$snapshot, &$paused): void {
            self::assertInstanceOf(BeforeModelCallEvent::class, $event);
            if (!$paused) {
                $paused = true;
                $snapshot = $event->agent->takeSnapshot();
                throw new InterruptException(new Interrupt('pause', 'pause'));
            }
        });
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$snapshot): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            if ($event->result?->text() === 'first complete') {
                self::assertInstanceOf(Snapshot::class, $snapshot);
                $event->agent->loadSnapshot($snapshot);
                $event->resume = 'follow-up';
            }
        });
        $agent->addMiddleware(MiddlewareStages::agentStream()->input(), static function (AgentStreamContext $context) use (&$passes): AgentStreamContext {
            $passes[] = self::texts($context->messages);
            return $context;
        });

        self::assertSame(StopReason::Interrupt, $agent->invoke('start')->stopReason);
        $result = $agent->resume(['pause' => true]);

        self::assertSame([['start'], [], ['follow-up']], $passes);
        self::assertSame([['start'], ['startfollow-up']], array_map(self::texts(...), $model->inputs));
        self::assertSame(['startfollow-up', 'final'], self::texts($agent->messages()));
        self::assertSame('final', $result->text());
        self::assertSame(2, $model->calls);
    }

    public function testGoalRetriesMergeTransformedInputAfterRestoringThePostInputSnapshot(): void
    {
        $model = new AgenticScriptedModel([
            Events::text('failed first attempt'),
            Events::text('failed second attempt'),
            Events::text('brief'),
        ]);
        $loop = new GoalLoop(
            goal: static fn (Message $response): bool => $response->text() === 'brief',
            maxAttempts: 3,
            preserveContext: false,
            resumePromptTemplate: static fn (): string => 'goal retry',
        );
        $agent = new Agent(new AgentConfig(
            $model,
            messages: [Message::user('earlier task'), Message::assistant('earlier answer')],
            plugins: [$loop],
        ));
        $inputs = [];
        $agent->addMiddleware(MiddlewareStages::agentStream()->input(), static function (AgentStreamContext $context) use (&$inputs): AgentStreamContext {
            $inputs[] = self::texts($context->messages);
            if (count($inputs) === 1) {
                return $context->withMessages([new Message(
                    Role::User,
                    [new TextBlock('transformed task')],
                    ['custom' => ['source' => 'middleware']],
                    'goal-input-id',
                )]);
            }
            return $context->withMessages([Message::user('transformed retry ' . count($inputs))]);
        });

        $result = $agent->invoke('original task');

        self::assertTrue($loop->lastResult($agent)?->passed);
        self::assertSame([['original task'], ['goal retry'], ['goal retry']], $inputs);
        self::assertSame([
            ['earlier task', 'earlier answer', 'transformed task'],
            ['earlier task', 'earlier answer', 'transformed tasktransformed retry 2'],
            ['earlier task', 'earlier answer', 'transformed tasktransformed retry 3'],
        ], array_map(self::texts(...), $model->inputs));
        self::assertSame(['user', 'assistant', 'user', 'assistant'], array_map(
            static fn (Message $message): string => $message->role->value,
            $agent->messages(),
        ));
        self::assertSame('goal-input-id', $agent->messages()[2]->trackingId);
        self::assertSame(['custom' => ['source' => 'middleware']], $agent->messages()[2]->metadata);
        self::assertSame('brief', $result->text());
        self::assertSame(3, $model->calls);
    }

    public function testPreparedContinuationsStayDeferredAndCombineWithTransformedResumeInput(): void
    {
        $model = new AgenticScriptedModel([Events::text('first'), Events::text('second')]);
        $agent = new Agent(new AgentConfig($model));
        $appended = 0;
        $abandoned = 0;
        $passes = [];
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$appended, &$abandoned): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            if ($event->result?->text() !== 'first') {
                return;
            }
            $event->addContinuation(new ContinuationInput(
                'deferred',
                onAppended: static function () use (&$appended): void {
                    $appended++;
                },
                onAbandoned: static function () use (&$abandoned): void {
                    $abandoned++;
                },
            ));
            $event->resume = 'public resume';
        });
        $agent->addMiddleware(MiddlewareStages::agentStream()->input(), static function (AgentStreamContext $context) use (&$passes, &$appended): AgentStreamContext {
            $passes[] = self::texts($context->messages);
            self::assertSame(0, $appended);
            if (count($passes) === 2) {
                self::assertSame(['start', 'first'], self::texts($context->agent->messages()));
                return $context->withMessages([Message::user('middleware extra')]);
            }
            return $context;
        });

        self::assertSame('second', $agent->invoke('start')->text());

        self::assertSame([['start'], ['public resume']], $passes);
        self::assertSame(['start', 'first', 'deferredmiddleware extra', 'second'], self::texts($agent->messages()));
        self::assertSame(1, $appended);
        self::assertSame(0, $abandoned);
    }

    public function testShortCircuitOfAContinuationPassAbandonsItWithoutAppending(): void
    {
        $model = new ScriptedModel([Events::text('first')]);
        $agent = new Agent(new AgentConfig($model));
        $appended = 0;
        $abandoned = 0;
        $passes = 0;
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$appended, &$abandoned): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            if ($event->result?->text() === 'first') {
                $event->addContinuation(new ContinuationInput(
                    'deferred',
                    onAppended: static function () use (&$appended): void {
                        $appended++;
                    },
                    onAbandoned: static function () use (&$abandoned): void {
                        $abandoned++;
                    },
                ));
            }
        });
        $agent->addMiddleware(MiddlewareStages::agentStream(), static function (AgentStreamContext $context, callable $next) use (&$passes): Generator {
            if (++$passes === 2) {
                self::assertSame([], $context->messages);
                return self::syntheticResult($context, 'cached continuation');
            }
            return yield from $next($context);
        });

        self::assertSame('cached continuation', $agent->invoke('start')->text());
        self::assertSame(['start', 'first'], self::texts($agent->messages()));
        self::assertSame(0, $appended);
        self::assertSame(1, $abandoned);
        self::assertSame(1, $model->calls);
    }

    public function testInterruptOfAContinuationPassDoesNotReplayAbandonedInputOrAnEmptyUserTurn(): void
    {
        $model = new ScriptedModel([Events::text('first'), Events::text('resumed')]);
        $agent = new Agent(new AgentConfig($model));
        $abandoned = 0;
        $passes = 0;
        $queued = false;
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$queued, &$abandoned): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            if (!$queued && $event->result?->text() === 'first') {
                $queued = true;
                $event->addContinuation(new ContinuationInput('deferred', onAbandoned: static function () use (&$abandoned): void {
                    $abandoned++;
                }));
            }
        });
        $agent->addMiddleware(MiddlewareStages::agentStream(), static function (AgentStreamContext $context, callable $next) use (&$passes): Generator {
            if (++$passes > 1) {
                self::assertSame([], $context->messages);
                $context->interrupt('continuation approval');
            }
            return yield from $next($context);
        });

        $interrupted = $agent->invoke('start');
        self::assertSame(StopReason::Interrupt, $interrupted->stopReason);
        self::assertSame(1, $abandoned);
        $resumed = $agent->resume([$interrupted->interrupts[0]->id => true]);

        self::assertSame('resumed', $resumed->text());
        self::assertSame(['start', 'first', 'resumed'], self::texts($agent->messages()));
        self::assertSame(2, $model->calls);
        self::assertSame(3, $passes);
    }

    #[DataProvider('resumeStages')]
    public function testResumePassesHaveNoNewInputAndForwardReplacementState(string $stage): void
    {
        $model = new ScriptedModel($stage === 'tool'
            ? [Events::toolUse('lookup', 't1', '{}'), Events::text('done')]
            : [Events::text('done')]);
        $tool = FunctionTool::fromCallable(static fn (): string => 'result', 'lookup');
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));
        $first = true;
        $agent->addHook($stage === 'tool' ? BeforeToolCallEvent::class : BeforeModelCallEvent::class, static function () use (&$first): void {
            if ($first) {
                $first = false;
                throw new InterruptException(new Interrupt('approval', 'approval'));
            }
        });
        $replacement = new StateStore(['resumed state' => true]);
        $passes = [];
        $agent->addMiddleware(MiddlewareStages::agentStream()->input(), static function (AgentStreamContext $context) use (&$passes, $replacement): AgentStreamContext {
            $passes[] = self::texts($context->messages);
            return count($passes) === 2 ? $context->withInvocationState($replacement) : $context;
        });

        self::assertSame(StopReason::Interrupt, $agent->invoke('start')->stopReason);
        $result = $agent->resume(['approval' => true]);

        self::assertSame('done', $result->text());
        self::assertSame([['start'], []], $passes);
        self::assertSame(['resumed state' => true], $result->invocationState);
        self::assertSame($stage === 'tool' ? 2 : 1, $model->calls);
        self::assertSame('start', $agent->messages()[0]->text());
        self::assertFalse($agent->isInterrupted());
    }

    /** @return iterable<string, array{string}> */
    public static function resumeStages(): iterable
    {
        yield 'before model' => ['model'];
        yield 'before tool' => ['tool'];
    }

    public function testCopiedAgentStreamContextPreservesItsGateAcrossResume(): void
    {
        $model = new AgenticScriptedModel([Events::text('done')]);
        $agent = new Agent(new AgentConfig($model));
        $agent->addMiddleware(MiddlewareStages::agentStream(), static function (AgentStreamContext $context, callable $next): Generator {
            $modified = $context->replace(
                messages: [Message::user('replacement')],
                invocationState: new StateStore(['replacement state' => true]),
            );
            $modified->interrupt('copied gate');
            return yield from $next($modified);
        });

        $interrupted = $agent->invoke('original');
        self::assertSame([], $agent->messages());
        self::assertSame(0, $model->calls);
        $result = $agent->resume([$interrupted->interrupts[0]->id => false]);

        self::assertSame(['replacement'], self::texts($model->inputs[0]));
        self::assertSame(['replacement state' => true], $result->invocationState);
        self::assertFalse($agent->isInterrupted());
    }

    public function testAgentStreamGateAfterAToolInterruptRetainsTheToolResumeRoute(): void
    {
        $model = new ScriptedModel([Events::toolUse('lookup', 't1', '{}'), Events::text('done')]);
        $calls = 0;
        $tool = FunctionTool::fromCallable(static function () use (&$calls): string {
            $calls++;
            return 'result';
        }, 'lookup');
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));
        $first = true;
        $agent->addHook(BeforeToolCallEvent::class, static function () use (&$first): void {
            if ($first) {
                $first = false;
                throw new InterruptException(new Interrupt('tool approval', 'tool approval'));
            }
        });
        $agent->addMiddleware(MiddlewareStages::agentStream(), static function (AgentStreamContext $context, callable $next): Generator {
            $result = yield from $next($context);
            self::assertInstanceOf(AgentResult::class, $result);
            if ($result->stopReason === StopReason::Interrupt) {
                $context->interrupt('outer approval');
            }
            return $result;
        });

        $interrupted = $agent->invoke('start');
        self::assertSame(StopReason::Interrupt, $interrupted->stopReason);
        self::assertCount(2, $interrupted->interrupts);
        $responses = [];
        foreach ($interrupted->interrupts as $interrupt) {
            $responses[$interrupt->id] = true;
        }
        $result = $agent->resume($responses);

        self::assertSame('done', $result->text());
        self::assertSame(1, $calls);
        self::assertSame(2, $model->calls, 'The model turn that requested the tool is not replayed.');
        self::assertCount(4, $agent->messages());
        self::assertFalse($agent->isInterrupted());
    }

    public function testSequentialGatesRetainEarlierResponsesAndExposeOnlyUnansweredApprovals(): void
    {
        $model = new ScriptedModel([Events::text('done')]);
        $agent = new Agent(new AgentConfig($model));
        $agent->addMiddleware(MiddlewareStages::agentStream(), static function (AgentStreamContext $context, callable $next): Generator {
            $copy = $context->replace();
            self::assertNotSame($context, $copy);
            self::assertSame($context->invocationState, $copy->invocationState);
            $copy->interrupt('first approval');
            $copy->interrupt('second approval');
            return yield from $next($copy);
        });

        $first = $agent->invoke('start');
        self::assertCount(1, $first->interrupts);
        self::assertSame('first approval', $first->interrupts[0]->name);
        $second = $agent->resume([$first->interrupts[0]->id => 'first response']);
        self::assertCount(1, $second->interrupts);
        self::assertSame('second approval', $second->interrupts[0]->name);
        self::assertSame(0, $model->calls);
        self::assertSame([], $agent->messages());
        $result = $agent->resume([$second->interrupts[0]->id => 'second response']);

        self::assertSame('done', $result->text());
        self::assertSame(['start', 'done'], self::texts($agent->messages()));
        self::assertSame(1, $model->calls);
        self::assertFalse($agent->isInterrupted());
    }

    public function testMiddlewareExceptionsStillRunTheOuterAfterInvocationHookOnce(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([])));
        $error = new \RuntimeException('middleware failure');
        $afterCalls = 0;
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use ($error, &$afterCalls): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            self::assertSame($error, $event->error);
            $afterCalls++;
        });
        $agent->addMiddleware(MiddlewareStages::agentStream(), static function (AgentStreamContext $context, callable $next) use ($error): Generator {
            if ($context->messages !== []) {
                throw $error;
            }
            return yield from $next($context);
        });

        try {
            $agent->invoke('start');
            self::fail('The middleware exception must propagate.');
        } catch (\RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertSame(1, $afterCalls);
        self::assertSame([], $agent->messages());
    }

    public function testPublicToolInputRegistrationCanUseACopiedContext(): void
    {
        $tool = FunctionTool::fromCallable(static fn (string $value): string => $value, 'echo_value');
        $model = new ScriptedModel([Events::toolUse('echo_value', 't1', '{"value":"original"}'), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));
        $agent->addMiddleware(MiddlewareStages::executeTool()->input(), static fn (ExecuteToolContext $context): ExecuteToolContext => $context->withToolUse(
            new ToolUseBlock($context->toolUse->name, $context->toolUse->toolUseId, ['value' => 'replacement']),
        ));

        $agent->invoke('start');

        $result = $agent->messages()[2]->content[0]->toArray();
        self::assertSame('replacement', $result['toolResult']['content'][0]['text']);
    }

    #[DataProvider('replacementModes')]
    public function testStructuredOutputRequestIsExposedPreservedByCopyAndCanBeCleared(bool $clear): void
    {
        $model = new class extends Model {
            /** @var list<StreamOptions|null> */
            public array $options = [];

            public function supportsStructuredOutput(): bool
            {
                return true;
            }

            /** @return iterable<ModelStreamEvent> */
            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                $this->options[] = $options;
                yield from Events::text('{"answer":"ok"}');
            }
        };
        $agent = new Agent(new AgentConfig($model));
        $observed = null;
        $agent->addMiddleware(MiddlewareStages::invokeModel()->input(), static function (InvokeModelContext $context) use ($clear, &$observed): InvokeModelContext {
            $observed = $context->structuredOutputRequest;
            return $clear ? $context->withStructuredOutputRequest(null) : $context->replace(systemPrompt: 'middleware prompt');
        });
        $result = $agent->invoke('JSON please', new InvokeOptions(structuredOutputSchema: [
            'type' => 'object',
            'properties' => ['answer' => ['type' => 'string']],
            'required' => ['answer'],
        ]));

        self::assertInstanceOf(StructuredOutputRequest::class, $observed);
        self::assertSame($clear ? null : $observed, $model->options[0]?->structuredOutput);
        self::assertSame(['answer' => 'ok'], $result->structuredOutput);
    }

    /** @param list<Message> $messages
     * @return list<string>
     */
    private static function texts(array $messages): array
    {
        return array_map(static fn (Message $message): string => $message->text(), $messages);
    }

    private static function syntheticResult(AgentStreamContext $context, string $text): AgentResult
    {
        return new AgentResult(
            Message::assistant($text),
            StopReason::EndTurn,
            $context->agent->messages(),
            $context->invocationState->all(),
        );
    }
}
