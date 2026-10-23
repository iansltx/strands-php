<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Generator;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\AgentEvent;
use Strands\Agent\AgentResult;
use Strands\Agent\PendingInvocation;
use Strands\Exceptions\ConfigurationException;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Middleware\AgentStreamContext;
use Strands\Middleware\ExecuteToolContext;
use Strands\Middleware\InvokeModelContext;
use Strands\Middleware\MiddlewareInterruptResult;
use Strands\Middleware\MiddlewareResult;
use Strands\Middleware\MiddlewareStages;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Models\StreamResult;
use Strands\Support\Uuid5;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ModelStateScriptedModel;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;

/**
 * Agent-level integration tests for the three middleware stages: InvokeModelStage,
 * ExecuteToolStage and the internal AgentStreamStage.
 *
 * Registry/composition semantics are pinned by UpstreamMiddlewareTest; this file pins how
 * the agent drives them — what each context carries, which store the model sees, and how a
 * stage interrupt becomes a resumable pending invocation.
 */
final class UpstreamAgentMiddlewareTest extends TestCase
{
    // ------------------------------------------------------------------ invokeModel

    public function testInvokeModelInputHandlerAppendsAMessageTheModelSees(): void
    {
        $model = new AgenticScriptedModel([Events::text('ok')]);
        $agent = new Agent(new AgentConfig($model));

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::invokeModel()->input(),
            static function (InvokeModelContext $context): InvokeModelContext {
                $context->messages[] = Message::user('injected by middleware');

                return $context;
            },
        );

        $result = $agent->invoke('hello');

        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertCount(2, $model->inputs[0]);
        self::assertSame('injected by middleware', $model->inputs[0][1]->text());
        // The injected message is scoped to the call — it never lands in the agent history.
        self::assertCount(2, $agent->messages());
    }

    public function testInvokeModelInputHandlerReplacesTheModelForThatCall(): void
    {
        $original = new AgenticScriptedModel([Events::text('original')]);
        $replacement = new ScriptedModel([Events::text('replacement')]);
        $agent = new Agent(new AgentConfig($original));

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::invokeModel()->input(),
            static function (InvokeModelContext $context) use ($replacement): InvokeModelContext {
                $context->model = $replacement;

                return $context;
            },
        );

        $result = $agent->invoke('hello');

        self::assertSame('replacement', $result->text());
        self::assertSame(0, $original->calls);
        self::assertSame(1, $replacement->calls);
        // Replacement is per-call: the agent's own model is untouched.
        self::assertSame($original, $agent->model());
    }

    public function testInvokeModelInputHandlerRewritesSystemPromptAndToolSpecs(): void
    {
        $model = new AgenticScriptedModel([Events::text('ok')]);
        $agent = new Agent(new AgentConfig(
            model: $model,
            tools: [$this->pingTool()],
            systemPrompt: 'original prompt',
        ));

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::invokeModel()->input(),
            static function (InvokeModelContext $context): InvokeModelContext {
                $context->systemPrompt = 'rewritten prompt';
                $context->toolSpecs = [];

                return $context;
            },
        );

        $agent->invoke('hello');

        $options = $model->options[0];
        self::assertInstanceOf(StreamOptions::class, $options);
        self::assertSame('rewritten prompt', $options->systemPrompt);
        self::assertSame([], $options->toolSpecs);
    }

    public function testInvokeModelOutputHandlerTransformsTheAssistantTurn(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('raw')])));

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::invokeModel()->output(),
            static function (MiddlewareResult $result): MiddlewareResult {
                $streamResult = $result->value;
                self::assertInstanceOf(StreamResult::class, $streamResult);

                return $result->withValue(new StreamResult(
                    Message::assistant(strtoupper($streamResult->message->text())),
                    $streamResult->stopReason,
                    $streamResult->metadata,
                    $streamResult->redaction,
                ));
            },
        );

        $result = $agent->invoke('hello');

        self::assertSame('RAW', $result->text());
        self::assertSame('RAW', $agent->messages()[1]->text());
    }

    public function testInvokeModelWrapHandlerObservesEventsAndPassesThrough(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')])));
        $seen = 0;

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::invokeModel(),
            static function (InvokeModelContext $context, callable $next) use (&$seen): Generator {
                $seen++;
                $result = yield from $next($context);
                self::assertInstanceOf(StreamResult::class, $result);

                return $result;
            },
        );

        $stream = $agent->stream('hello');
        $events = [];
        foreach ($stream as $event) {
            $events[] = $event;
        }

        self::assertSame(1, $seen);
        self::assertSame('ok', $stream->getReturn()->text());
        self::assertSame(['messageAdded', 'messageAdded'], $this->agentEventTypes($events));
    }

    public function testInvokeModelModelStateIsSnapshottedAroundTheChain(): void
    {
        $model = new ModelStateScriptedModel([Events::text('ok')], ['fromModel' => 'yes']);
        $agent = new Agent(new AgentConfig(model: $model, modelState: ['seed' => 1]));

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::invokeModel()->input(),
            static function (InvokeModelContext $context): InvokeModelContext {
                // Mutating the live store must not leak into the call: the model is handed the
                // pre-chain snapshot.
                $context->agent->modelState->set('fromMiddleware', 'leaked');

                return $context;
            },
        );

        $agent->invoke('hello');

        self::assertSame(['seed' => 1], $model->observedState[0]);
        // On success the provider's own writes survive; the middleware's do not.
        self::assertSame(['seed' => 1, 'fromModel' => 'yes'], $agent->modelState->all());
    }

    // ------------------------------------------------------------------ executeTool

    public function testExecuteToolWrapHandlerShortCircuitsWithASyntheticResult(): void
    {
        $calls = [];
        $agent = $this->toolAgent(
            $calls,
            [Events::toolUse('ping', 'tool-1', '{}'), Events::text('cached')],
        );

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::executeTool(),
            static function (ExecuteToolContext $context, callable $next): Generator {
                if ($context->toolUse->name === 'ping') {
                    // Never calls $next, so the real tool never runs.
                    return new ToolResultBlock(
                        toolUseId: $context->toolUse->toolUseId,
                        status: 'success',
                        content: [new TextBlock('from cache')],
                    );
                }

                return yield from $next($context);
            },
        );

        $result = $agent->invoke('go');

        self::assertCount(0, $calls);
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame('from cache', $this->toolResultText($result->messages[2]));
        // The loop used the synthetic result, so the model saw it and asked for no more tools.
        self::assertSame('cached', $result->messages[3]->text());
    }

    public function testExecuteToolInputHandlerRewritesTheToolInput(): void
    {
        $calls = [];
        $agent = $this->toolAgent(
            $calls,
            [Events::toolUse('echo', 'tool-1', '{"value":"original"}'), Events::text('done')],
        );
        $seen = null;

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::executeTool()->input(),
            static function (ExecuteToolContext $context) use (&$seen): ExecuteToolContext {
                $seen = $context->toolUse->input;
                $context->toolUse = new ToolUseBlock(
                    $context->toolUse->name,
                    $context->toolUse->toolUseId,
                    ['value' => 'rewritten'],
                );

                return $context;
            },
        );

        $result = $agent->invoke('go');

        self::assertSame(['value' => 'original'], $seen);
        // The rewritten tool use is what the terminal executes.
        self::assertCount(1, $calls);
        self::assertSame(['value' => 'rewritten'], $calls[0]['input']);
        self::assertSame('rewritten', $this->toolResultText($result->messages[2]));
    }

    public function testExecuteToolMiddlewareInterruptGatesThenResumes(): void
    {
        $calls = [];
        $agent = $this->toolAgent(
            $calls,
            [Events::toolUse('ping', 'tool-1', '{}'), Events::text('done')],
        );

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::executeTool()->wrap(),
            static function (ExecuteToolContext $context, callable $next): Generator {
                $approval = $context->interrupt('approve', reason: 'ok?');
                self::assertInstanceOf(MiddlewareInterruptResult::class, $approval);
                self::assertSame('yes', $approval->response);

                return yield from $next($context);
            },
        );

        $interruptId = sprintf('v1:middleware_execute_tool:tool-1:%s', Uuid5::of('approve'));
        $interrupted = $agent->invoke('go');

        self::assertSame(StopReason::Interrupt, $interrupted->stopReason);
        self::assertCount(0, $calls);
        self::assertCount(1, $interrupted->interrupts);
        self::assertSame($interruptId, $interrupted->interrupts[0]->id);
        self::assertSame('before_tool_call', $this->pendingInvocation($agent)->stage);

        $resumed = $agent->resume([$interruptId => 'yes']);

        self::assertSame(StopReason::EndTurn, $resumed->stopReason);
        self::assertCount(1, $calls);
        self::assertSame('pong', $this->toolResultText($resumed->messages[2]));
        self::assertFalse($agent->isInterrupted());
    }

    // ------------------------------------------------------------------ agentStream

    public function testAgentStreamGateInterruptsBeforeNextAndResumesToCompletion(): void
    {
        $model = new AgenticScriptedModel([Events::text('approved')]);
        $agent = new Agent(new AgentConfig($model));
        $asks = 0;

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::agentStream(),
            static function (AgentStreamContext $context, callable $next) use (&$asks): Generator {
                $asks++;
                if ($asks === 1) {
                    $context->interrupt('human gate', reason: 'approve?');
                }
                $approval = $context->interrupt('human gate', reason: 'approve?');
                self::assertInstanceOf(MiddlewareInterruptResult::class, $approval);
                self::assertSame('approved', $approval->response);

                return yield from $next($context);
            },
        );

        $interruptId = sprintf('v1:middleware_agent_stream:%s', Uuid5::of('human gate'));
        $interrupted = $agent->invoke('go');

        self::assertSame(StopReason::Interrupt, $interrupted->stopReason);
        self::assertSame([], $interrupted->messages);
        self::assertCount(1, $interrupted->interrupts);
        self::assertSame($interruptId, $interrupted->interrupts[0]->id);
        self::assertTrue($agent->isInterrupted());
        self::assertSame(0, $model->calls);

        $resumed = $agent->resume([$interruptId => 'approved']);

        self::assertSame(StopReason::EndTurn, $resumed->stopReason);
        self::assertSame('approved', $resumed->text());
        self::assertFalse($agent->isInterrupted());
        self::assertCount(2, $resumed->messages);
        self::assertSame('go', $resumed->messages[0]->text());
        // One gate run for the interrupted pass, one for the replayed pass.
        self::assertSame(2, $asks);
    }

    public function testAgentStreamInterruptSnapshotIsThePassStartSnapshot(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('approved')])));

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::agentStream(),
            static function (AgentStreamContext $context, callable $next): Generator {
                $context->interrupt('gate');

                return yield from $next($context);
            },
        );

        $agent->invoke('go');

        $pending = $this->pendingInvocation($agent);
        self::assertSame('agent_stream', $pending->stage);
        // The gate fired before the pass appended anything, so the pending snapshot is the
        // pre-pass history — resuming replays the whole pass from that point.
        self::assertSame([], $pending->snapshot->messages);
        self::assertSame('go', $pending->input);
        self::assertNull($pending->resumedFrom);
    }

    public function testAgentStreamLateInterruptAfterTheResultIsRefused(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])));

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::agentStream(),
            static function (AgentStreamContext $context, callable $next): Generator {
                $result = yield from $next($context);
                self::assertInstanceOf(AgentResult::class, $result);
                $context->interrupt('too late');

                return $result;
            },
        );

        try {
            $agent->invoke('go');
            self::fail('Expected the late agent-stream interrupt to be refused.');
        } catch (\RuntimeException $exception) {
            self::assertSame(
                'interrupt_name=<too late> | agent-stream middleware interrupted after the pass produced its result | interrupt before the pass produces its assistant turn',
                $exception->getMessage(),
            );
            self::assertInstanceOf(InterruptException::class, $exception->getPrevious());
        }

        // The refusal releases the agent rather than stranding it in an interrupt cycle.
        self::assertFalse($agent->isInterrupted());
        self::assertSame('done', $agent->messages()[1]->text());
    }

    public function testAgentStreamResumeModeInterruptRegistersResumedFromAndResumes(): void
    {
        $calls = [];
        $agent = $this->toolAgent(
            $calls,
            [Events::toolUse('ping', 'tool-1', '{}'), Events::text('done')],
        );

        // Gate only once the assistant has already asked for the tool, i.e. on the resume that
        // replays a tool interrupt rather than on the original fresh pass.
        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::agentStream(),
            static function (AgentStreamContext $context, callable $next): Generator {
                // Resume passes have no new input; inspect durable history for the pending tool.
                $history = $context->agent->messages();
                $last = $history[count($history) - 1] ?? null;
                if ($last instanceof Message && $last->toolUses() !== []) {
                    $context->interrupt('gate');
                }

                return yield from $next($context);
            },
        );

        $gateToolCalls = true;
        $agent->addHook(
            BeforeToolCallEvent::class,
            static function (object $event) use (&$gateToolCalls): void {
                if (!$event instanceof BeforeToolCallEvent || !$gateToolCalls) {
                    return;
                }
                $gateToolCalls = false;

                throw new InterruptException(new Interrupt('tool-approval', 'approval', [
                    'tool' => $event->toolUse->name,
                ]));
            },
        );

        $interrupted = $agent->invoke('go');
        self::assertSame(StopReason::Interrupt, $interrupted->stopReason);
        self::assertSame('before_tool_call', $this->pendingInvocation($agent)->stage);

        $gated = $agent->resume(['tool-approval' => 'yes']);

        self::assertSame(StopReason::Interrupt, $gated->stopReason);
        self::assertCount(0, $calls);
        $pending = $this->pendingInvocation($agent);
        self::assertSame('agent_stream', $pending->stage);
        self::assertNotNull($pending->resumedFrom);
        self::assertSame('before_tool_call', $pending->resumedFrom->stage);
        self::assertNull($pending->input);

        $resumed = $agent->resume([sprintf('v1:middleware_agent_stream:%s', Uuid5::of('gate')) => 'ok']);

        self::assertSame(StopReason::EndTurn, $resumed->stopReason);
        self::assertCount(1, $calls);
        self::assertSame('done', $resumed->text());
        self::assertFalse($agent->isInterrupted());
    }

    public function testAgentStreamPendingWithoutARouteIsRejected(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([])));
        $pending = new PendingInvocation(stage: 'agent_stream', snapshot: $agent->takeSnapshot());

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Unsupported pending invocation stage "agent_stream".');

        $this->drain($this->privateGenerator($agent, 'resumeAgentStreamPending', [$pending]));
    }

    // ------------------------------------------------------------------ wiring

    public function testFastPathWithoutMiddlewareIsUnchanged(): void
    {
        $model = new ScriptedModel([Events::text('plain')]);
        $agent = new Agent(new AgentConfig($model));

        self::assertSame($agent->middlewareRegistry(), $agent->middlewareRegistry());
        self::assertFalse($agent->middlewareRegistry()->hasHandlers(MiddlewareStages::agentStream()));
        self::assertFalse($agent->middlewareRegistry()->hasHandlers(MiddlewareStages::invokeModel()));
        self::assertFalse($agent->middlewareRegistry()->hasHandlers(MiddlewareStages::executeTool()));

        $stream = $agent->stream('hello');
        $events = [];
        foreach ($stream as $event) {
            $events[] = $event;
        }

        $result = $stream->getReturn();
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame('plain', $result->text());
        self::assertSame(1, $model->calls);
        self::assertCount(2, $result->messages);
        self::assertSame(['messageAdded', 'messageAdded'], $this->agentEventTypes($events));
    }

    public function testMiddlewareRegisteredAfterConstructionAppliesOnTheNextInvoke(): void
    {
        $model = new AgenticScriptedModel([Events::text('first'), Events::text('second')]);
        $agent = new Agent(new AgentConfig($model));

        self::assertSame('first', $agent->invoke('one')->text());
        self::assertCount(1, $model->inputs[0]);

        $agent->middlewareRegistry()->addMiddleware(
            MiddlewareStages::invokeModel()->input(),
            static function (InvokeModelContext $context): InvokeModelContext {
                $context->messages[] = Message::user('middleware sees me');

                return $context;
            },
        );

        self::assertSame('second', $agent->invoke('two')->text());
        // The second call carries the first turn's history plus the middleware's addition.
        self::assertSame('one', $model->inputs[1][0]->text());
        self::assertSame('two', $model->inputs[1][2]->text());
        self::assertSame('middleware sees me', $model->inputs[1][3]->text());
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Agent with a `ping` tool (returns "pong") and an `echo` tool (returns its `value`).
     *
     * @param list<array{tool: string, input: array<string, mixed>}> $calls Receives every tool
     *   invocation, so `count($calls)` is the number of times the real tools ran.
     * @param list<list<ModelStreamEvent>> $scripts
     */
    private function toolAgent(array &$calls, array $scripts): Agent
    {
        $calls = [];
        $ping = new FunctionTool(
            'ping',
            'Returns pong.',
            ['type' => 'object'],
            static function (array $input) use (&$calls): string {
                $calls[] = ['tool' => 'ping', 'input' => $input];

                return 'pong';
            },
        );
        $echo = new FunctionTool(
            'echo',
            'Echoes the value.',
            [
                'type' => 'object',
                'properties' => ['value' => ['type' => 'string']],
                'required' => ['value'],
            ],
            static function (array $input) use (&$calls): string {
                $calls[] = ['tool' => 'echo', 'input' => $input];

                return $input['value'];
            },
        );

        return new Agent(new AgentConfig(model: new ScriptedModel($scripts), tools: [$ping, $echo]));
    }

    private function pingTool(): FunctionTool
    {
        return new FunctionTool('ping', 'Returns pong.', ['type' => 'object'], static fn (): string => 'pong');
    }

    /**
     * @param list<object> $events
     * @return list<string>
     */
    private function agentEventTypes(array $events): array
    {
        $types = [];
        foreach ($events as $event) {
            if ($event instanceof AgentEvent) {
                $types[] = $event->type;
            }
        }

        return $types;
    }

    private function toolResultText(Message $message): string
    {
        $block = $message->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $block);
        $text = $block->content[0];
        self::assertInstanceOf(TextBlock::class, $text);

        return $text->text;
    }

    private function pendingInvocation(Agent $agent): PendingInvocation
    {
        $property = new ReflectionProperty(Agent::class, 'pendingInvocation');
        $pending = $property->getValue($agent);
        self::assertInstanceOf(PendingInvocation::class, $pending);

        return $pending;
    }

    /**
     * @param list<mixed> $arguments
     * @return Generator<int, object, mixed, mixed>
     */
    private function privateGenerator(Agent $agent, string $method, array $arguments): Generator
    {
        $reflection = new ReflectionMethod(Agent::class, $method);
        $generator = $reflection->invokeArgs($agent, $arguments);
        self::assertInstanceOf(Generator::class, $generator);

        return $generator;
    }

    /**
     * @param Generator<int, object, mixed, mixed> $generator
     */
    private function drain(Generator $generator): mixed
    {
        foreach ($generator as $_) {
        }

        return $generator->getReturn();
    }
}
