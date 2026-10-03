<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\AfterToolsEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Hooks\BeforeToolsEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\JsonBlock;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class UpstreamAgentBatchHooksTest extends TestCase
{
    public function testCancellationBypassesPerToolHooksAndAfterToolsCanEndTurn(): void
    {
        $model = new ScriptedModel([Events::toolUse('missing', 'one', '{}')]);
        $agent = new Agent(new AgentConfig($model));
        $agent->addHook(BeforeToolsEvent::class, static function (object $event): void {
            self::assertInstanceOf(BeforeToolsEvent::class, $event);
            self::assertCount(1, $event->message->toolUses());
            $event->cancel = 'batch denied';
        });
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event): void {
            self::fail('Cancelled batches cannot invoke per-tool hooks.');
        });
        $agent->addHook(AfterToolsEvent::class, static function (object $event): void {
            self::assertInstanceOf(AfterToolsEvent::class, $event);
            self::assertInstanceOf(ToolResultBlock::class, $event->message->content[0]);
            self::assertSame('batch denied', $event->message->content[0]->content[0]->toArray()['text']);
            $event->endTurn = 'finished without another model call';
        });
        $result = $agent->invoke('work');
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame('finished without another model call', $result->text());
        self::assertSame(1, $model->calls);
        self::assertCount(4, $result->messages);
    }

    public function testCleanupCallbacksReverseAndAcceptContentBlocks(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::toolUse('missing', 'one', '{}')])));
        $order = [];
        $agent->addHook(AfterToolsEvent::class, static function (object $event) use (&$order): void {
            self::assertInstanceOf(AfterToolsEvent::class, $event);
            $order[] = 'first';
            $event->endTurn = [new TextBlock('done'), new JsonBlock(['ok' => true])];
        });
        $agent->addHook(AfterToolsEvent::class, static function (object $event) use (&$order): void {
            $order[] = 'second';
        });
        $result = $agent->invoke('work');
        self::assertSame(['second', 'first'], $order);
        self::assertSame('done', $result->text());
        self::assertCount(2, $result->lastMessage->content);
        self::assertSame(['ok' => true], $result->json());
    }

    public function testBeforeBatchInterruptSkipsCleanupAndResumes(): void
    {
        $model = new ScriptedModel([Events::toolUse('missing', 'one', '{}'), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model));
        $cleanup = 0;
        $agent->addHook(BeforeToolsEvent::class, static function (object $event): void {
            self::assertInstanceOf(BeforeToolsEvent::class, $event);
            if ($event->agent->interrupts() === []) {
                throw new InterruptException(new Interrupt('batch', 'approval'));
            }
        });
        $agent->addHook(AfterToolsEvent::class, static function (object $event) use (&$cleanup): void {
            $cleanup++;
        });
        self::assertTrue($agent->invoke('work')->isInterrupted());
        self::assertSame(0, $cleanup);
        self::assertSame('done', $agent->resume(['batch' => true])->text());
        self::assertSame(1, $cleanup);
        self::assertSame(2, $model->calls);
    }

    public function testPerToolInterruptRunsBatchCleanupBeforeInvocationCleanup(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::toolUse('missing', 'one', '{}')])));
        $order = [];
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event): void {
            throw new InterruptException(new Interrupt('tool', 'approval'));
        });
        $agent->addHook(AfterToolsEvent::class, static function (object $event) use (&$order): void {
            self::assertInstanceOf(AfterToolsEvent::class, $event);
            self::assertSame([], $event->message->content);
            $order[] = 'tools';
        });
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$order): void {
            $order[] = 'invocation';
        });
        self::assertTrue($agent->invoke('work')->isInterrupted());
        self::assertSame(['tools', 'invocation'], $order);
    }

    public function testInterruptedBatchResumesOnlyRemainingTools(): void
    {
        $first = Events::toolUse('missing', 'one', '{}');
        $second = Events::toolUse('missing', 'two', '{}');
        $batch = array_merge(array_slice($first, 0, 4), array_slice($second, 1, 3), array_slice($first, 4));
        $agent = new Agent(new AgentConfig(new ScriptedModel([$batch, Events::text('done')])));
        $executions = [];
        $resultCounts = [];
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event) use (&$executions): void {
            self::assertInstanceOf(BeforeToolCallEvent::class, $event);
            if ($event->toolUse->toolUseId === 'two' && $event->agent->interrupts() === []) {
                throw new InterruptException(new Interrupt('second', 'approval'));
            }
            $executions[] = $event->toolUse->toolUseId;
        });
        $agent->addHook(AfterToolsEvent::class, static function (object $event) use (&$resultCounts): void {
            self::assertInstanceOf(AfterToolsEvent::class, $event);
            $resultCounts[] = count($event->message->content);
        });
        self::assertTrue($agent->invoke('work')->isInterrupted());
        self::assertSame(['one'], $executions);
        self::assertSame('done', $agent->resume(['second' => true])->text());
        self::assertSame(['one', 'two'], $executions);
        self::assertSame([1, 2], $resultCounts);
        self::assertCount(2, $agent->messages()[2]->content);
    }

    public function testCleanupRunsWhenToolHookThrows(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::toolUse('missing', 'one', '{}')])));
        $cleaned = false;
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event): void {
            throw new \RuntimeException('hook failed');
        });
        $agent->addHook(AfterToolsEvent::class, static function (object $event) use (&$cleaned): void {
            $cleaned = true;
        });
        try {
            $agent->invoke('work');
            self::fail('Expected hook exception.');
        } catch (\RuntimeException $exception) {
            self::assertSame('hook failed', $exception->getMessage());
        }
        self::assertTrue($cleaned);
    }
}
