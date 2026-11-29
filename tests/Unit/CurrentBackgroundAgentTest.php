<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\BackgroundTasks\BackgroundTasksConfig;
use Strands\BackgroundTasks\InProcessTaskManager;
use Strands\BackgroundTasks\TaskExecution;
use Strands\BackgroundTasks\TaskStatus;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Messages\StopReason;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Middleware\ExecuteToolContext;
use Strands\Middleware\MiddlewareStages;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class CurrentBackgroundAgentTest extends TestCase
{
    public function testAgenticToolRunsAlongsideForegroundWorkAndDeliversThroughHistory(): void
    {
        $backgroundStarted = new DeferredFuture();
        $foregroundDone = new DeferredFuture();
        $history = [];
        $slow = new FunctionTool('slow', 'Background work.', ['type' => 'object', 'additionalProperties' => false], static function (
            array $input,
            ToolContext $context,
        ) use (
            $backgroundStarted,
            $foregroundDone,
            &$history,
        ): string {
            self::assertSame([], $input);
            $history[] = 'slow started';
            $backgroundStarted->complete(null);
            $foregroundDone->getFuture()->await(new TimeoutCancellation(1));
            $context->invocationState->set('finished', true);
            $history[] = 'slow finished';

            return 'background answer';
        });
        $fast = new FunctionTool('fast', 'Foreground work.', ['type' => 'object'], static function () use (
            $backgroundStarted,
            $foregroundDone,
            &$history,
        ): string {
            $backgroundStarted->getFuture()->await(new TimeoutCancellation(1));
            $history[] = 'fast finished';
            $foregroundDone->complete(null);

            return 'foreground answer';
        });
        $first = Events::toolUse('slow', 'one', '{"_background_execution":true}');
        $second = Events::toolUse('fast', 'two', '{}');
        $batch = array_merge(array_slice($first, 0, 4), array_slice($second, 1, 3), array_slice($first, 4));
        $model = new AgenticScriptedModel([$batch, Events::text('summary')]);
        $agent = new Agent(new AgentConfig($model, tools: [$slow, $fast], backgroundTasks: true));
        $settled = [];
        $seenByMiddleware = [];
        $agent->addMiddleware(MiddlewareStages::executeTool()->input(), static function (mixed $context) use (&$seenByMiddleware): ExecuteToolContext {
            self::assertInstanceOf(ExecuteToolContext::class, $context);
            $seenByMiddleware[] = $context->toolUse->name;

            return $context;
        });
        $agent->addHook(AfterToolCallEvent::class, static function (object $event) use (&$settled): void {
            self::assertInstanceOf(AfterToolCallEvent::class, $event);
            $settled[] = [$event->toolUse->name, $event->result->content[0]->toArray()];
        });

        $result = $agent->invoke('start');

        self::assertSame(['slow started', 'fast finished', 'slow finished'], $history);
        self::assertEqualsCanonicalizing(['slow', 'fast'], $seenByMiddleware);
        self::assertSame([
            ['fast', ['text' => 'foreground answer']], ['slow', ['text' => 'background answer']],
        ], $settled);
        self::assertSame('summary', $result->text());
        self::assertSame(['finished' => true], $result->invocationState);
        self::assertSame([], $agent->backgroundTaskManager()?->list());
        self::assertArrayNotHasKey('strands.background_tasks', $agent->appState->all());
        self::assertStringContainsString('_background_execution', Json::encode($model->options[0]->toolSpecs ?? []));
        self::assertStringContainsString('Background task dispatched', Json::encode($agent->messages()));
        self::assertStringContainsString('strands_manage_background_task', Json::encode($agent->messages()));
        self::assertStringContainsString('background answer', Json::encode($agent->messages()));
        $agent->shutdown();
    }

    public function testBackgroundToolInterruptResumesTheSameTaskThroughTheNormalAgentEntryPoint(): void
    {
        $runs = 0;
        $tool = new FunctionTool('check', 'Confirm background work.', ['type' => 'object'], static function (
            array $input,
            ToolContext $context,
        ) use (&$runs): string {
            $response = $context->interrupt('confirm');
            self::assertSame(0, $response);
            $runs++;

            return 'confirmed';
        });
        $model = new AgenticScriptedModel([Events::toolUse('check', 'one', '{}'), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool], backgroundTasks: new BackgroundTasksConfig(always: ['check'])));

        $waiting = $agent->invoke('start');
        self::assertSame(StopReason::Interrupt, $waiting->stopReason);
        self::assertStringStartsWith('v1:background_task:bg-', $waiting->interrupts[0]->id);
        self::assertSame(0, $runs);
        self::assertSame('done', $agent->resume([$waiting->interrupts[0]->id => 0])->text());
        self::assertSame(1, $runs);
        self::assertSame([], $agent->backgroundTaskManager()?->list());
        $agent->shutdown();
    }

    public function testBackgroundCancellationIsOptInAndIdleCancellationDoesNotCarryForward(): void
    {
        $model = new AgenticScriptedModel([Events::text('next invocation completed')]);
        $agent = new Agent(new AgentConfig($model, backgroundTasks: new BackgroundTasksConfig(waitForCompletion: false)));
        $manager = $agent->backgroundTaskManager();
        self::assertInstanceOf(InProcessTaskManager::class, $manager);
        $release = new DeferredFuture();
        $task = $manager->submit(
            new ToolUseBlock('slow', 'work', []),
            new StateStore(),
            static function (TaskExecution $execution) use ($release): ToolResultBlock {
                $release->getFuture()->await($execution->cancellation);
                return new ToolResultBlock('work', 'success', []);
            },
        );
        try {
            $agent->cancel();
            self::assertSame(StopReason::Cancelled, $agent->invoke('cancelled invocation')->stopReason);
            self::assertFalse($manager->get($task->id)->status->isTerminal());
            self::assertSame(0, $model->calls);

            $agent->cancel(message: 'Background stop only', afterCurrentTools: true, cancelBackgroundTasks: true);
            self::assertSame(TaskStatus::Cancelled, $manager->get($task->id)->status);
            self::assertFalse($agent->isCancelled());
            self::assertSame('next invocation completed', $agent->invoke('continue')->text());
        } finally {
            $release->complete();
            $agent->shutdown();
        }
    }

    public function testBackgroundToolAbortIsDeliveredAsCancelledAndLetsTheAgentFinish(): void
    {
        $tool = new FunctionTool('work', 'Run an independent operation.', [], static function (): never {
            $cancellation = new DeferredCancellation();
            $cancellation->cancel();
            $cancellation->getCancellation()->throwIfRequested();
            throw new \LogicException('The independently cancelled operation was allowed to proceed.');
        });
        $model = new AgenticScriptedModel([Events::toolUse('work', 'one', '{}'), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool], backgroundTasks: new BackgroundTasksConfig(always: ['work'])));

        try {
            self::assertSame('done', $agent->invoke('start')->text());
            $delivery = array_last($model->inputs[1]);
            self::assertNotNull($delivery);
            $result = $delivery->content[0] ?? null;
            self::assertInstanceOf(ToolResultBlock::class, $result);
            self::assertSame('success', $result->status);
            self::assertCount(1, $result->content);
            $metadata = $result->content[0]->toArray()['json'];
            self::assertSame('one', $metadata['tool_use_id']);
            self::assertSame('cancelled', $metadata['status']);
            self::assertArrayNotHasKey('error', $metadata);
            self::assertSame([], $agent->backgroundTaskManager()?->list());
        } finally {
            $agent->shutdown();
        }
    }
}
