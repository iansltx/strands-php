<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvocationContext;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Limits;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\StructuredOutputError;
use Strands\Harness\Config;
use Strands\Harness\Harness;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptState;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\Usage;
use Strands\MultiAgent\Graph;
use Strands\MultiAgent\GraphEdge;
use Strands\MultiAgent\Swarm;
use Strands\MultiAgent\SwarmHandoff;
use Strands\MultiAgent\SwarmMemberResult;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\StructuredOutputTool;
use Strands\Tools\ToolContext;

final class UpstreamAgentLimitsTest extends TestCase
{
    public function testDefaultAgentAndHarnessContinueUntilTheModelStops(): void
    {
        $script = [];
        for ($index = 1; $index <= 21; $index++) {
            $script[] = Events::toolUse('step', 'step-' . $index, '{}');
        }
        $script[] = Events::text('finished');
        $tool = new FunctionTool('step', 'Finish one step.', [], static fn (): string => 'step finished');
        $model = new ScriptedModel($script);
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));

        self::assertSame('finished', $agent->invoke('complete the work')->text());
        self::assertSame(22, $model->calls);

        $harnessModel = new ScriptedModel($script);
        $harness = Harness::create(Config::define([
            'builtinTools' => [], 'builtinPlugins' => [], 'session' => false, 'memory' => false, 'skills' => false,
            'contextManager' => false, 'agentConfig' => ['backgroundTasks' => false],
        ]), $harnessModel, tools: [$tool]);
        self::assertSame('finished', $harness->invoke('complete the work')->text());
        self::assertSame(22, $harnessModel->calls);

        $boundedModel = new ScriptedModel($script);
        $bounded = new Agent(new AgentConfig($boundedModel, tools: [$tool], maxIterations: 2));
        self::assertSame(StopReason::ToolUse, $bounded->invoke('complete at most two steps')->stopReason);
        self::assertSame(2, $boundedModel->calls);
    }

    public function testStructuredOutputStopsAfterAnInvalidForcedRetryWithoutAnAttemptBudget(): void
    {
        $model = new ScriptedModel([Events::text('draft'), Events::text('invalid final answer'), Events::text('{"ok":true}')]);
        $agent = new Agent(new AgentConfig($model));
        try {
            $agent->invoke('format the answer', new InvokeOptions(structuredOutputSchema: [
                'type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']], 'required' => ['ok'],
            ]));
            self::fail('Expected the forced retry to fail validation.');
        } catch (StructuredOutputError) {
            self::assertSame(2, $model->calls);
        }
    }

    public function testTurnBudgetFinishesToolResultsAndDoesNotInvokeNextModel(): void
    {
        $model = new ScriptedModel([Events::toolUse('unknown', 'one', '{}')]);
        $agent = new Agent(new AgentConfig($model));
        $result = $agent->invoke('work', new InvokeOptions(limits: new Limits(turns: 1)));

        self::assertSame(StopReason::LimitTurns, $result->stopReason);
        self::assertSame(1, $model->calls);
        self::assertInstanceOf(ToolResultBlock::class, $result->lastMessage->content[0]);
        self::assertCount(3, $result->messages);
    }

    public function testTokenBudgetPriorityAndSoftOvershoot(): void
    {
        foreach (
            [
            [new Limits(outputTokens: 2), StopReason::LimitOutputTokens],
            [new Limits(outputTokens: 2, totalTokens: 4), StopReason::LimitTotalTokens],
            [new Limits(turns: 1, outputTokens: 2, totalTokens: 4), StopReason::LimitTurns],
            ] as [$limits, $reason]
        ) {
            $events = Events::toolUse('unknown', 'one', '{}');
            $events[] = new ModelMetadataEvent(new Usage(20, 10));
            $model = new ScriptedModel([$events]);
            $agent = new Agent(new AgentConfig($model));
            $result = $agent->invoke('work', new InvokeOptions(limits: $limits));

            self::assertSame($reason, $result->stopReason);
            self::assertSame(1, $model->calls);
            self::assertSame(10, $result->metrics->accumulatedUsage->outputTokens);
        }
    }

    public function testBudgetsResetForEachInvocationAndNormalEndTurnWins(): void
    {
        $model = new ScriptedModel([
            Events::toolUse('unknown', 'one', '{}'),
            Events::toolUse('unknown', 'two', '{}'),
            Events::text('done'),
        ]);
        $agent = new Agent(new AgentConfig($model));
        $options = new InvokeOptions(limits: new Limits(turns: 1));
        self::assertSame(StopReason::LimitTurns, $agent->invoke('one', $options)->stopReason);
        self::assertSame(StopReason::LimitTurns, $agent->invoke('two', $options)->stopReason);
        self::assertSame(StopReason::EndTurn, $agent->invoke('three', $options)->stopReason);
        self::assertSame(3, $model->calls);
    }

    public function testNonPositiveBudgetsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Limits(turns: 0);
    }

    public function testAgentToolSharesTurnsAndPerModelUsage(): void
    {
        $childModel = new ScriptedModel([Events::text('child work')]);
        $childModel->updateConfig(['modelId' => 'child-model']);
        $child = new Agent(new AgentConfig($childModel));
        $parentModel = new ScriptedModel([
            [...Events::toolUse('child', 'one', '{"input":"work"}'), new ModelMetadataEvent(new Usage(4, 2))],
            Events::text('unused'),
        ]);
        $parent = new Agent(new AgentConfig($parentModel, tools: [$child->asTool(name: 'child')]));

        $result = $parent->invoke('delegate', new InvokeOptions(limits: new Limits(turns: 2)));
        $request = $result->invocationContext;
        self::assertInstanceOf(InvocationContext::class, $request);
        self::assertSame(StopReason::LimitTurns, $result->stopReason);
        self::assertSame(1, $parentModel->calls);
        self::assertSame(1, $childModel->calls);
        self::assertSame(2, $request->turnsTaken());
        self::assertSame(11, $request->usage()->totalTokens());
        self::assertSame(['scripted', 'child-model'], array_column($request->usageByModel(), 'modelId'));
        self::assertSame(6, $result->metrics->latestAgentInvocation()?->usage->totalTokens());

        $history = $parent->messages();
        $again = $parent->invoke('try again', new InvokeOptions(invocationContext: $request));
        self::assertSame($request, $again->invocationContext);
        self::assertSame(StopReason::LimitTurns, $again->stopReason);
        self::assertSame($history, $parent->messages());
    }

    public function testAuxiliaryCallsContributeTokensWithoutTakingParentTurns(): void
    {
        $auxModel = new ScriptedModel([Events::text('classified')]);
        $auxAgent = new Agent(new AgentConfig($auxModel));
        $tool = FunctionTool::fromCallable(static function (ToolContext $toolContext) use ($auxAgent): string {
            self::assertInstanceOf(InvocationContext::class, $toolContext->invocationContext);
            $auxiliary = InvocationContext::auxiliary($toolContext->invocationContext);
            $result = $auxAgent->invoke('classify', new InvokeOptions(invocationContext: $auxiliary));
            self::assertSame(1, $result->invocationContext?->turnsTaken());
            self::assertSame(1, $toolContext->invocationContext->turnsTaken());

            return $result->text();
        }, 'classify');
        $model = new ScriptedModel([
            Events::toolUse('classify', 'classification', '{}'),
            Events::text('unused'),
        ]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));

        $result = $agent->invoke('work', new InvokeOptions(limits: new Limits(turns: 1)));
        self::assertSame(1, $auxModel->calls);
        self::assertSame(StopReason::LimitTurns, $result->stopReason);
        self::assertSame(5, $result->invocationContext?->usage()->totalTokens());
        self::assertInstanceOf(ToolResultBlock::class, $result->lastMessage->content[0]);
        self::assertSame('classified', $result->lastMessage->content[0]->content[0]->toArray()['text']);
    }

    public function testGraphAndSwarmUseTheSameRequestAcrossNodes(): void
    {
        foreach (['graph', 'swarm'] as $kind) {
            $first = new ScriptedModel([Events::text('first completed')]);
            $second = new ScriptedModel([Events::text('second completed')]);
            $agents = ['first' => new Agent(new AgentConfig($first)), 'second' => new Agent(new AgentConfig($second))];
            $orchestrator = $kind === 'graph'
                ? new Graph($agents, [new GraphEdge('first', 'second')], 'first')
                : new Swarm(
                    $agents,
                    'first',
                    handoffDecider: static fn(SwarmMemberResult $member): ?SwarmHandoff => $member->memberId === 'first'
                        ? new SwarmHandoff('first', 'second', 'Continue from here')
                        : null,
                );

            $result = $orchestrator->run('work', new InvokeOptions(limits: new Limits(turns: 1)));
            self::assertSame(1, $first->calls);
            self::assertSame(0, $second->calls);
            self::assertInstanceOf(InvocationContext::class, $result->invocationContext);
            $request = $result->invocationContext;
            self::assertSame(1, $request->turnsTaken());
            self::assertSame(5, $request->usage()->totalTokens());
        }
    }

    public function testHookRetriesAccumulateUsageWithinOneTurn(): void
    {
        $model = new ScriptedModel([Events::text('retry this'), Events::text('accepted')]);
        $agent = new Agent(new AgentConfig($model));
        $before = null;
        $agent->addHook(BeforeInvocationEvent::class, static function (object $event) use (&$before): void {
            self::assertInstanceOf(BeforeInvocationEvent::class, $event);
            self::assertNotNull($event->messages);
            self::assertSame('work', $event->messages[0]->text());
            $before = $event->invocationContext;
        });
        $agent->addHook(AfterModelCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(AfterModelCallEvent::class, $event);
            $event->retry = $event->attemptCount === 1;
        });

        $result = $agent->invoke('work', new InvokeOptions(limits: new Limits(turns: 1)));
        self::assertSame('accepted', $result->text());
        self::assertSame($before, $result->invocationContext);
        self::assertInstanceOf(InvocationContext::class, $result->invocationContext);
        $request = $result->invocationContext;
        self::assertSame(1, $request->turnsTaken());
        self::assertSame(10, $request->usage()->totalTokens());
        self::assertSame(10, $result->metrics->latestAgentInvocation()?->usage->totalTokens());
    }

    public function testStructuredOutputAttemptsCountInvalidToolResultsAndForcedText(): void
    {
        $model = new ScriptedModel([
            Events::toolUse(StructuredOutputTool::NAME, 'invalid', '{}'),
            Events::text('not structured'),
            Events::text('still not structured'),
        ]);
        $agent = new Agent(new AgentConfig($model));
        $result = $agent->invoke('work', new InvokeOptions(
            structuredOutputSchema: [
                'type' => 'object',
                'required' => ['answer'],
                'properties' => ['answer' => ['type' => 'string']],
            ],
            limits: new Limits(structuredOutputAttempts: 2),
        ));

        self::assertSame(StopReason::LimitStructuredOutputAttempts, $result->stopReason);
        self::assertSame(3, $model->calls);
        self::assertSame('still not structured', $result->text());
        $messages = $agent->messages();
        self::assertSame('still not structured', $messages[count($messages) - 1]->text());
    }

    public function testProviderStopReasonMappings(): void
    {
        self::assertSame(StopReason::LimitTurns, StopReason::fromProvider('limit_turns'));
        self::assertSame(StopReason::LimitOutputTokens, StopReason::fromProvider('limit_output_tokens'));
        self::assertSame(StopReason::LimitTotalTokens, StopReason::fromProvider('limit_total_tokens'));
    }

    public function testBlankInputIsRejectedBeforeEnteringConversation(): void
    {
        $model = new ScriptedModel([Events::text('done')]);
        $agent = new Agent(new AgentConfig($model));
        foreach (['', " \n\t", [new TextBlock(' ')]] as $input) {
            try {
                $agent->invoke($input);
                self::fail('Expected invalid input to be rejected.');
            } catch (\InvalidArgumentException) {
                self::assertSame([], $agent->messages());
            }
        }
        self::assertSame(0, $model->calls);
        self::assertSame('done', $agent->invoke(new JsonBlock(['value' => 0]))->text());
    }

    public function testMissingToolUseBlocksRetryOnceAndDiscardInvalidMessages(): void
    {
        $invalid = Events::text('missing call', StopReason::ToolUse);
        $model = new ScriptedModel([$invalid, Events::text('recovered'), $invalid, $invalid]);
        $agent = new Agent(new AgentConfig($model));

        $result = $agent->invoke('work');
        self::assertSame('recovered', $result->text());
        self::assertSame(2, $model->calls);
        self::assertSame(1, $result->invocationContext?->turnsTaken());
        self::assertSame(['work', 'recovered'], array_map(static fn(Message $message) => $message->text(), $agent->messages()));

        $this->expectException(ModelException::class);
        $agent->invoke('work again');
    }

    public function testCancellationFromBeforeToolHookSkipsTheCallback(): void
    {
        $calls = 0;
        $tool = FunctionTool::fromCallable(static function () use (&$calls): string {
            $calls++;

            return 'executed';
        }, 'perform');
        $model = new ScriptedModel([Events::toolUse('perform', 'tool-1', '{}')]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(BeforeToolCallEvent::class, $event);
            $event->agent->cancel('cancelled before tool execution');
        });

        $result = $agent->invoke('work');
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertSame('cancelled before tool execution', $result->text());
        self::assertSame(1, $model->calls);
        self::assertSame(0, $calls);
    }

    public function testNullInterruptResponseFailsWithoutAnsweringOtherInterrupts(): void
    {
        $state = new InterruptState();
        $state->activate([new Interrupt('one', 'One'), new Interrupt('two', 'Two')]);
        try {
            $state->resume(['one' => false, 'two' => null]);
            self::fail('Expected a null response to fail.');
        } catch (\InvalidArgumentException) {
            self::assertNull($state->all()[0]->response);
            self::assertNull($state->all()[1]->response);
        }

        $state->resume(['one' => false, 'two' => 0]);
        self::assertFalse($state->all()[0]->response);
        self::assertSame(0, $state->all()[1]->response);
    }
}
