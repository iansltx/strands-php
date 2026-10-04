<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Generator;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Interrupt\InterruptState;
use Strands\Middleware\AgentStreamContext;
use Strands\Middleware\ExecuteToolContext;
use Strands\Middleware\InvokeModelContext;
use Strands\Middleware\MiddlewarePhase;
use Strands\Middleware\MiddlewareRegistry;
use Strands\Middleware\MiddlewareResult;
use Strands\Middleware\MiddlewareStage;
use Strands\Middleware\MiddlewareStages;
use Strands\Middleware\ResolveMiddlewareInterrupt;
use Strands\Support\Uuid5;
use Strands\Messages\Message;
use Strands\Messages\ToolUseBlock;
use Strands\Tests\Fixtures\ScriptedModel;
use TypeError;

final class UpstreamMiddlewareTest extends TestCase
{
    public function testComposeFastPathReturnsTerminalUntouched(): void
    {
        $registry = new MiddlewareRegistry();
        $terminal = static function (mixed $context): Generator {
            yield 'event';
            return $context;
        };

        self::assertSame($terminal, $registry->compose(MiddlewareStages::invokeModel(), $terminal));
    }

    public function testInvokeStreamsEventsUnchangedAndPropagatesTerminalReturn(): void
    {
        $registry = new MiddlewareRegistry();
        $stage = MiddlewareStages::invokeModel();

        $generator = $registry->invoke(
            $stage,
            'context',
            static function (mixed $context): Generator {
                yield $context . '-a';
                yield $context . '-b';

                return 42;
            },
        );

        $events = [];
        foreach ($generator as $event) {
            $events[] = $event;
        }

        self::assertSame(['context-a', 'context-b'], $events);
        self::assertSame(42, $generator->getReturn());
    }

    public function testHandlersAreScopedPerStage(): void
    {
        $registry = new MiddlewareRegistry();
        $invokeModel = MiddlewareStages::invokeModel();
        $executeTool = MiddlewareStages::executeTool();
        $seen = [];

        $registry->addMiddleware($invokeModel->wrap(), static function (mixed $context, callable $next) use (&$seen): Generator {
            $seen[] = 'invokeModel';

            return yield from $next($context);
        });

        $generator = $registry->invoke($executeTool, 'ctx', static function (mixed $context): Generator {
            yield 'event';

            return 'result';
        });

        foreach ($generator as $event) {
        }

        self::assertSame([], $seen);
        self::assertSame('result', $generator->getReturn());
    }

    public function testBareStageRegistrationDefaultsToWrapPhase(): void
    {
        $registry = new MiddlewareRegistry();
        $stage = MiddlewareStages::executeTool();
        $log = [];

        // A wrap handler is invoked with ($context, $next); an input-phase misregistration
        // would call it with one argument and fail with an ArgumentCountError.
        $registry->addMiddleware($stage, static function (mixed $context, callable $next) use (&$log): Generator {
            $log[] = 'wrap-start';
            yield from $next($context);
            $log[] = 'wrap-end';
        });

        $generator = $registry->invoke($stage, 'ctx', static function (mixed $context): Generator {
            yield 'event';

            return 'result';
        });

        $events = [];
        foreach ($generator as $event) {
            $events[] = $event;
        }

        self::assertSame(['event'], $events);
        self::assertSame(['wrap-start', 'wrap-end'], $log);
    }

    public function testInputHandlersTransformContextInRegistrationOrder(): void
    {
        $registry = new MiddlewareRegistry();
        $stage = MiddlewareStages::agentStream();
        $log = [];

        $registry->addMiddleware(
            $stage->input(),
            static function (mixed $context) use (&$log): string {
                $log[] = 'input-1:' . $context;

                return $context . '-in1';
            },
        );
        $registry->addMiddleware(
            $stage->input(),
            static function (mixed $context) use (&$log): string {
                $log[] = 'input-2:' . $context;

                return $context . '-in2';
            },
        );

        $seen = [];
        $generator = $registry->invoke($stage, 'seed', static function (mixed $context) use (&$seen): Generator {
            $seen[] = $context;
            yield 'event';

            return 'result';
        });

        foreach ($generator as $event) {
        }

        self::assertSame(['input-1:seed', 'input-2:seed-in1'], $log);
        self::assertSame(['seed-in1-in2'], $seen);
        self::assertSame('result', $generator->getReturn());
    }

    public function testOutputHandlersTransformReturnedResultInnerFirstThenOuter(): void
    {
        $registry = new MiddlewareRegistry();
        $stage = MiddlewareStages::invokeModel();
        $received = [];

        $registry->addMiddleware(
            $stage->output(),
            static function (MiddlewareResult $result) use (&$received): MiddlewareResult {
                $received[] = 'outer:' . $result->value;

                return $result->withValue($result->value . '|out-outer');
            },
        );
        $registry->addMiddleware(
            $stage->output(),
            static function (MiddlewareResult $result) use (&$received): MiddlewareResult {
                $received[] = 'inner:' . $result->value;

                return $result->withValue($result->value . '|out-inner');
            },
        );

        $generator = $registry->invoke($stage, null, static function (mixed $context): Generator {
            yield 'event';

            return 'final';
        });

        foreach ($generator as $event) {
        }

        self::assertSame('final|out-inner|out-outer', $generator->getReturn());
        self::assertSame(
            ['inner:final', 'outer:final|out-inner'],
            $received,
        );
    }

    public function testOutputHandlerReceivesResultWrapperAndRejectsForeignReturns(): void
    {
        $registry = new MiddlewareRegistry();
        $stage = MiddlewareStages::invokeModel();

        $registry->addMiddleware(
            $stage->output(),
            static fn (): string => 'not-a-wrapper',
        );

        $generator = $registry->invoke($stage, null, static function (mixed $context): Generator {
            yield 'event';

            return 'final';
        });

        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('Output handler must return a MiddlewareResult, got string');

        foreach ($generator as $event) {
        }
    }

    public function testWrapHandlerCanShortCircuitWithoutCallingNext(): void
    {
        $registry = new MiddlewareRegistry();
        $stage = MiddlewareStages::invokeModel();
        $terminalCalled = false;

        $registry->addMiddleware($stage, static function (mixed $context, callable $next): Generator {
            yield 'cached-event';

            return 'cached:result';
        });
        $registry->addMiddleware(
            $stage->output(),
            static function (MiddlewareResult $result): MiddlewareResult {
                return $result->withValue($result->value . '|out');
            },
        );

        $generator = $registry->invoke(
            $stage,
            'ctx',
            static function (mixed $context) use (&$terminalCalled): Generator {
                $terminalCalled = true;
                yield 'terminal-event';

                return 'terminal';
            },
        );

        $events = [];
        foreach ($generator as $event) {
            $events[] = $event;
        }

        self::assertSame(['cached-event'], $events);
        self::assertSame('cached:result|out', $generator->getReturn());
        self::assertFalse($terminalCalled);
    }

    public function testWrapHandlerObservesEventsAndTransformsReturnValue(): void
    {
        $registry = new MiddlewareRegistry();
        $stage = MiddlewareStages::invokeModel();
        $observed = [];

        $registry->addMiddleware(
            $stage,
            static function (mixed $context, callable $next) use (&$observed): Generator {
                $inner = $next($context);
                $events = [];
                foreach ($inner as $event) {
                    $events[] = $event;
                    yield $event;
                }
                $observed = $events;

                return $inner->getReturn() . '-observed';
            },
        );

        $generator = $registry->invoke($stage, 'ctx', static function (mixed $context): Generator {
            yield 'event-a';
            yield 'event-b';

            return 'result';
        });

        $events = [];
        foreach ($generator as $event) {
            $events[] = $event;
        }

        self::assertSame(['event-a', 'event-b'], $events);
        self::assertSame(['event-a', 'event-b'], $observed);
        self::assertSame('result-observed', $generator->getReturn());
    }

    public function testPhaseOrderingPinsTheHandlerOnion(): void
    {
        $registry = new MiddlewareRegistry();
        $stage = MiddlewareStages::agentStream();
        $log = [];

        $registry->addMiddleware(
            $stage->input(),
            static function (mixed $context) use (&$log): string {
                $log[] = 'input-1';

                return $context . '-in1';
            },
        );
        $registry->addMiddleware(
            $stage->input(),
            static function (mixed $context) use (&$log): string {
                $log[] = 'input-2';

                return $context . '-in2';
            },
        );
        $registry->addMiddleware(
            $stage->output(),
            static function (MiddlewareResult $result) use (&$log): MiddlewareResult {
                $log[] = 'output-1';

                return $result->withValue($result->value . '|out1');
            },
        );
        $registry->addMiddleware(
            $stage->output(),
            static function (MiddlewareResult $result) use (&$log): MiddlewareResult {
                $log[] = 'output-2';

                return $result->withValue($result->value . '|out2');
            },
        );
        $registry->addMiddleware(
            $stage->wrap(),
            static function (mixed $context, callable $next) use (&$log): Generator {
                $log[] = 'wrap-1-start';
                $result = yield from $next($context);
                $log[] = 'wrap-1-end';

                return $result;
            },
        );
        $registry->addMiddleware(
            $stage->wrap(),
            static function (mixed $context, callable $next) use (&$log): Generator {
                $log[] = 'wrap-2-start';
                $result = yield from $next($context);
                $log[] = 'wrap-2-end';

                return $result;
            },
        );

        $terminalContext = null;
        $generator = $registry->invoke(
            $stage,
            'seed',
            static function (mixed $context) use (&$terminalContext): Generator {
                $terminalContext = $context;
                yield 'terminal-event';

                return 'result';
            },
        );

        $events = [];
        foreach ($generator as $event) {
            $events[] = $event;
        }

        self::assertSame(['terminal-event'], $events);
        self::assertSame('result|out2|out1', $generator->getReturn());
        self::assertSame('seed-in1-in2', $terminalContext);
        self::assertSame(
            [
                'input-1',
                'input-2',
                'wrap-1-start',
                'wrap-2-start',
                'wrap-2-end',
                'wrap-1-end',
                'output-2',
                'output-1',
            ],
            $log,
        );
    }

    public function testWrapHandlersRunInReverseRegistrationOrderAroundTerminal(): void
    {
        $registry = new MiddlewareRegistry();
        $stage = MiddlewareStages::invokeModel();
        $log = [];

        foreach (range(1, 3) as $number) {
            $registry->addMiddleware(
                $stage,
                static function (mixed $context, callable $next) use (&$log, $number): Generator {
                    $log[] = 'wrap-' . $number . '-start';
                    $result = yield from $next($context);
                    $log[] = 'wrap-' . $number . '-end';

                    return $result . '|w' . $number;
                },
            );
        }

        $generator = $registry->invoke($stage, 'ctx', static function (mixed $context): Generator {
            yield 'event';

            return 'r';
        });

        foreach ($generator as $event) {
        }

        self::assertSame('r|w3|w2|w1', $generator->getReturn());
        self::assertSame(
            [
                'wrap-1-start',
                'wrap-2-start',
                'wrap-3-start',
                'wrap-3-end',
                'wrap-2-end',
                'wrap-1-end',
            ],
            $log,
        );
    }

    public function testDelegateOnlyWrapHandlerPropagatesEventsAndResult(): void
    {
        $registry = new MiddlewareRegistry();
        $stage = MiddlewareStages::executeTool();

        $registry->addMiddleware($stage, static function (mixed $context, callable $next): Generator {
            return yield from $next($context . '-wrap');
        });

        $generator = $registry->invoke($stage, 'ctx', static function (mixed $context): Generator {
            yield $context . '-event';

            return 42;
        });

        $events = [];
        foreach ($generator as $event) {
            $events[] = $event;
        }

        self::assertSame(['ctx-wrap-event'], $events);
        self::assertSame(42, $generator->getReturn());
    }

    public function testInvokeRejectsTerminalThatDoesNotReturnAGenerator(): void
    {
        $registry = new MiddlewareRegistry();

        $generator = $registry->invoke(
            MiddlewareStages::invokeModel(),
            'ctx',
            // @phpstan-ignore argument.type (bad terminal is intentional, exercising the run-time validation)
            static fn (mixed $context): string => 'not-a-generator',
        );

        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('Stage terminal must return a Generator, got string');

        foreach ($generator as $event) {
        }
    }

    public function testMiddlewareStagePhaseTokensAreBoundToTheStage(): void
    {
        $stage = new MiddlewareStage('custom');

        self::assertSame('custom', $stage->name);
        self::assertSame($stage, $stage->input()->stage);
        self::assertSame(MiddlewarePhase::Input, $stage->input()->phase);
        self::assertSame($stage, $stage->wrap()->stage);
        self::assertSame(MiddlewarePhase::Wrap, $stage->wrap()->phase);
        self::assertSame($stage, $stage->output()->stage);
        self::assertSame(MiddlewarePhase::Output, $stage->output()->phase);
    }

    public function testMiddlewareStagesAreMemoizedWithUpstreamNames(): void
    {
        self::assertSame(
            MiddlewareStages::invokeModel(),
            MiddlewareStages::invokeModel(),
        );
        self::assertSame(
            MiddlewareStages::executeTool(),
            MiddlewareStages::executeTool(),
        );
        self::assertSame(
            MiddlewareStages::agentStream(),
            MiddlewareStages::agentStream(),
        );

        self::assertSame('invokeModel', MiddlewareStages::invokeModel()->name);
        self::assertSame('executeTool', MiddlewareStages::executeTool()->name);
        self::assertSame('agentStream', MiddlewareStages::agentStream()->name);

        self::assertNotSame(MiddlewareStages::invokeModel(), MiddlewareStages::executeTool());
        self::assertNotSame(MiddlewareStages::executeTool(), MiddlewareStages::agentStream());
        self::assertNotSame(MiddlewareStages::agentStream(), MiddlewareStages::invokeModel());
    }

    public function testMiddlewarePhasesCarryUpstreamSortOrder(): void
    {
        self::assertSame(0, MiddlewarePhase::Input->order());
        self::assertSame(1, MiddlewarePhase::Output->order());
        self::assertSame(2, MiddlewarePhase::Wrap->order());
    }

    public function testMiddlewareResultWithReplacementValueReturnsANewInstance(): void
    {
        $result = new MiddlewareResult('original');
        $replaced = $result->withValue('transformed');

        self::assertNotSame($result, $replaced);
        self::assertSame('original', $result->value);
        self::assertSame('transformed', $replaced->value);
    }

    public function testResolvePrefersPriorResponseOverPreemptiveResponse(): void
    {
        $interrupt = new Interrupt(id: 'iid-1', name: 'approval', response: 'prior-response');

        $result = ResolveMiddlewareInterrupt::resolve(
            ['iid-1' => $interrupt],
            'iid-1',
            'approval',
            'reason',
            'preemptive-response',
        );

        self::assertSame('prior-response', $result->response);
    }

    public function testResolveUsesPreemptiveResponseWhenNoPriorResponseExists(): void
    {
        self::assertSame(
            'preemptive-response',
            ResolveMiddlewareInterrupt::resolve([], 'iid-1', 'approval', 'reason', 'preemptive-response')->response,
        );
    }

    public function testResolveIgnoresPriorInterruptWithoutResponse(): void
    {
        $interrupt = new Interrupt(id: 'iid-1', name: 'approval', response: null);

        self::assertSame(
            'preemptive-response',
            ResolveMiddlewareInterrupt::resolve(
                ['iid-1' => $interrupt],
                'iid-1',
                'approval',
                'reason',
                'preemptive-response',
            )->response,
        );
    }

    public function testResolveRaisesInterruptExceptionWithDeterministicId(): void
    {
        try {
            ResolveMiddlewareInterrupt::resolve([], 'v1:test:abc', 'approval', 'review reason', null);
            self::fail('Expected InterruptException.');
        } catch (InterruptException $exception) {
            $interrupt = $exception->interrupt;
            self::assertSame('v1:test:abc', $interrupt->id);
            self::assertSame('approval', $interrupt->name);
            self::assertSame('review reason', $interrupt->reason);
            self::assertNull($interrupt->response);
        }
    }

    public function testExecuteToolInterruptIdIsNamespacedByToolCall(): void
    {
        $agent = $this->makeAgent();
        $context = new ExecuteToolContext(
            agent: $agent,
            tool: null,
            toolUse: new ToolUseBlock('calculator', 'tc-123', ['a' => 2]),
            invocationState: new StateStore(),
            cancelSignal: null,
            interruptState: new InterruptState(),
        );

        $expectedId = sprintf(
            'v1:middleware_execute_tool:tc-123:%s',
            Uuid5::of('approval'),
        );

        $exceptionA = $this->catchInterrupt(fn (): mixed => $context->interrupt('approval', 'why not'));
        $exceptionB = $this->catchInterrupt(fn (): mixed => $context->interrupt('approval'));

        self::assertSame($expectedId, $exceptionA->interrupt->id);
        self::assertSame($expectedId, $exceptionB->interrupt->id);
        self::assertSame('why not', $exceptionA->interrupt->reason);

        $differentName = $this->catchInterrupt(fn (): mixed => $context->interrupt('other-gate'));
        self::assertNotSame($expectedId, $differentName->interrupt->id);
        self::assertSame(
            sprintf('v1:middleware_execute_tool:tc-123:%s', Uuid5::of('other-gate')),
            $differentName->interrupt->id,
        );
    }

    public function testExecuteToolInterruptResolvesFromLiveInterruptState(): void
    {
        $agent = $this->makeAgent();
        $interruptState = new InterruptState();
        $context = new ExecuteToolContext(
            agent: $agent,
            tool: null,
            toolUse: new ToolUseBlock('calculator', 'tc-123', []),
            invocationState: new StateStore(),
            cancelSignal: null,
            interruptState: $interruptState,
        );

        $exception = $this->catchInterrupt(fn (): mixed => $context->interrupt('approval'));

        // Executor side (upstream contract): the InterruptException handler registers the
        // interrupt into the live state as the single source of truth; the user resumes
        // with a response.
        $interruptState->activate([$exception->interrupt]);
        $interruptState->resume([$exception->interrupt->id => 'user said yes']);

        // A post-resume re-read through the SAME context resolves the live state's response.
        self::assertSame('user said yes', $context->interrupt('approval')->response);
    }

    public function testAgentStreamInterruptIdUsesUpstreamPrefix(): void
    {
        $agent = $this->makeAgent();
        $context = new AgentStreamContext($agent, [], new StateStore(), []);

        $expectedId = sprintf('v1:middleware_agent_stream:%s', Uuid5::of('gate'));
        $exception = $this->catchInterrupt(fn (): mixed => $context->interrupt('gate', 'reason'));

        self::assertSame($expectedId, $exception->interrupt->id);
        self::assertSame('gate', $exception->interrupt->name);
        self::assertSame('reason', $exception->interrupt->reason);

        self::assertSame(
            $expectedId,
            $this->catchInterrupt(fn (): mixed => $context->interrupt('gate'))->interrupt->id,
        );
    }

    public function testAgentStreamInterruptResolvesFromSnapshotMap(): void
    {
        $agent = $this->makeAgent();
        $interruptId = sprintf('v1:middleware_agent_stream:%s', Uuid5::of('gate'));

        $context = new AgentStreamContext(
            $agent,
            [],
            new StateStore(),
            [$interruptId => new Interrupt(id: $interruptId, name: 'gate', response: 'user said yes')],
        );

        self::assertSame('user said yes', $context->interrupt('gate')->response);
    }

    public function testInvokeModelContextSharesStateAndModelByReference(): void
    {
        $agent = $this->makeAgent();
        $model = $agent->model();
        $state = new StateStore(['key' => 'value']);
        $message = Message::user('hello');

        $context = new InvokeModelContext(
            agent: $agent,
            messages: [$message],
            systemPrompt: 'system prompt',
            toolSpecs: [],
            toolChoice: null,
            invocationState: $state,
            model: $model,
        );

        self::assertSame($agent, $context->agent);
        self::assertSame([$message], $context->messages);
        self::assertSame('system prompt', $context->systemPrompt);
        self::assertSame([], $context->toolSpecs);
        self::assertNull($context->toolChoice);
        self::assertSame($state, $context->invocationState);
        self::assertSame($model, $context->model);
        self::assertNull($context->projectedInputTokens);
        self::assertSame(0, $context->dynamicTrailingBlocks);

        // Upstream parity: the model field is replaceable per call by middleware.
        $replacement = new ScriptedModel([]);
        $context->model = $replacement;
        self::assertSame($replacement, $context->model);
        self::assertSame(0, $context->dynamicTrailingBlocks);
    }

    public function testExecuteToolContextFieldsAreExposedAndStateShared(): void
    {
        $agent = $this->makeAgent();
        $state = new StateStore();
        $toolUse = new ToolUseBlock('calculator', 'tc-1', ['a' => 1]);
        $context = new ExecuteToolContext(
            agent: $agent,
            tool: null,
            toolUse: $toolUse,
            invocationState: $state,
            cancelSignal: null,
            interruptState: new InterruptState(),
        );

        self::assertSame($agent, $context->agent);
        self::assertNull($context->tool);
        self::assertSame($toolUse, $context->toolUse);
        self::assertSame($state, $context->invocationState);
        self::assertNull($context->cancelSignal);
    }

    public function testAgentStreamContextExposesPassInputs(): void
    {
        $agent = $this->makeAgent();
        $state = new StateStore();
        $message = Message::assistant('hey');
        $context = new AgentStreamContext($agent, [$message], $state, []);

        self::assertSame($agent, $context->agent);
        self::assertSame([$message], $context->messages);
        self::assertSame($state, $context->invocationState);
    }

    public function testUuid5PinsRfc4122AndPythonSemantics(): void
    {
        // Well-known Python-docs vector: uuid.uuid5(uuid.NAMESPACE_DNS, 'python.org').
        self::assertSame(
            '886313e1-3b8a-5372-9b90-0c9aee199e5d',
            Uuid5::with('6ba7b810-9dad-11d1-80b4-00c04fd430c8', 'python.org'),
        );

        // uuid.uuid5(uuid.NAMESPACE_OID, 'python.org') — the namespace the middleware
        // interrupt ids use (verified against Python's uuid module).
        self::assertSame(
            'cd5d0bff-2444-5d26-ab53-4f7db1cb733d',
            Uuid5::with(Uuid5::NAMESPACE_OID, 'python.org'),
        );
        self::assertSame(
            'cd5d0bff-2444-5d26-ab53-4f7db1cb733d',
            Uuid5::of('python.org'),
        );

        $generated = Uuid5::of('any-name');
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $generated,
        );
        self::assertSame($generated, Uuid5::of('any-name'));
        self::assertNotSame($generated, Uuid5::of('other-name'));
    }

    public function testUuid5RejectsMalformedNamespace(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Namespace must be a 32 hex digit UUID.');

        Uuid5::with('not-a-namespace', 'name');
    }

    /**
     * Run a call, asserting it raises InterruptException, and return the caught exception.
     */
    private function catchInterrupt(callable $call): InterruptException
    {
        try {
            $call();

            self::fail('Expected InterruptException.');
        } catch (InterruptException $exception) {
            return $exception;
        }
    }

    private function makeAgent(): Agent
    {
        return new Agent(new AgentConfig(new ScriptedModel([])));
    }
}
