<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\DeferredFuture;
use Amp\Future;
use Amp\TimeoutCancellation;
use Generator;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\AgentEvent;
use Strands\Agent\Snapshot;
use Strands\Hooks\AfterToolsEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Messages\StopReason;
use Strands\Messages\ToolUseBlock;
use Strands\Models\ModelStreamEvent;
use Strands\Runtime\CancellationScope;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolStreamEvent;

use function Amp\async;

final class ConcurrentToolExecutorTest extends TestCase
{
    public function testSiblingEventsFollowReadinessAndHistoryFollowsModelOrder(): void
    {
        $releaseSlow = new DeferredFuture();
        $slow = FunctionTool::fromCallable(static function () use ($releaseSlow): Generator {
            yield new ToolStreamEvent('slow started');
            $releaseSlow->getFuture()->await(CancellationScope::current());
            yield new ToolStreamEvent('slow finished');

            return 'slow';
        }, 'slow');
        $fast = FunctionTool::fromCallable(static fn (): string => 'fast', 'fast');
        $model = new ScriptedModel([self::batch(['slow', 's'], ['fast', 'f']), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$slow, $fast]));

        $events = [];
        $stream = $agent->stream('run both');
        foreach ($stream as $event) {
            if (!$event instanceof AgentEvent || !is_array($event->data)) {
                continue;
            }
            if ($event->type === 'toolStreamUpdate') {
                $events[] = $event->data['data'];
            } elseif ($event->type === 'toolResult') {
                $id = $event->data['toolResult']['toolUseId'];
                $events[] = $id;
                if ($id === 'f') {
                    $releaseSlow->complete();
                }
            }
        }
        self::assertSame(['slow started', 'f', 'slow finished', 's'], $events);
        self::assertSame('done', $stream->getReturn()->text());
        self::assertSame(['s', 'f'], array_column($agent->messages()[2]->content, 'toolUseId'));
    }

    public function testPartialResumeAndSnapshotRestoreDoNotRepeatCompletedSiblings(): void
    {
        $calls = [];
        $answers = [];
        $approval = FunctionTool::fromCallable(static function (ToolContext $context) use (&$calls, &$answers): string {
            $id = $context->toolUse->toolUseId;
            $calls[] = $id;
            $answers[$id] = $context->interrupt('approval', $id);

            return 'reviewed ' . $id;
        }, 'approve');
        $save = FunctionTool::fromCallable(static function (ToolContext $context) use (&$calls): string {
            $calls[] = $context->toolUse->toolUseId;
            $context->invocationState->set('saved', true);

            return 'saved';
        }, 'save');
        $tools = [$approval, $save];
        $model = new ScriptedModel([self::batch(['approve', 'a'], ['save', 'b'], ['approve', 'c'])]);
        $agent = new Agent(new AgentConfig($model, tools: $tools));
        $completedAtCleanup = [];
        $agent->addHook(AfterToolsEvent::class, static function (AfterToolsEvent $event) use (&$completedAtCleanup): void {
            $completedAtCleanup[] = array_column($event->message->content, 'toolUseId');
        });

        $interrupted = $agent->invoke('run the batch');
        self::assertTrue($interrupted->isInterrupted());
        self::assertSame(['a', 'c'], array_column($interrupted->interrupts, 'reason'));
        self::assertSame(true, $interrupted->invocationState['saved']);
        $first = $interrupted->interrupts[0];
        $third = $interrupted->interrupts[1];

        $partlyResumed = $agent->resume([$first->id => false]);
        self::assertTrue($partlyResumed->isInterrupted());
        self::assertSame([$third->id], array_column($partlyResumed->interrupts, 'id'));
        self::assertSame(['a' => false], $answers);
        self::assertSame([['b'], ['a', 'b']], $completedAtCleanup);
        self::assertSame(1, $model->calls);

        $snapshot = Snapshot::fromArray(Json::decodeObject(Json::encode($agent->takeSnapshot())));
        $restoredModel = new ScriptedModel([Events::text('done')]);
        $restored = new Agent(new AgentConfig($restoredModel, tools: $tools));
        $restored->loadSnapshot($snapshot);
        $stream = $restored->streamResume([$third->id => 0]);
        $newResults = [];
        foreach ($stream as $event) {
            if ($event instanceof AgentEvent && $event->type === 'toolResult' && is_array($event->data)) {
                $newResults[] = $event->data['toolResult']['toolUseId'];
            }
        }
        self::assertSame(['c'], $newResults);
        self::assertSame('done', $stream->getReturn()->text());
        self::assertSame(['a' => false, 'c' => 0], $answers);
        self::assertSame(['a' => 2, 'b' => 1, 'c' => 3], array_count_values($calls));
        self::assertSame(['a', 'b', 'c'], array_column($restored->messages()[2]->content, 'toolUseId'));
        self::assertSame(1, $restoredModel->calls);
    }

    public function testBlockingToolFuturesSettleWhenBothToolsHaveStartedAndTheAgentIsCancelled(): void
    {
        $pending = new DeferredFuture();
        $started = [];
        $tool = FunctionTool::fromCallable(static function (ToolContext $context) use ($pending, &$started): Future {
            $started[] = $context->toolUse->toolUseId;
            if (count($started) === 2 && $context->agent instanceof Agent) {
                $context->agent->cancel('stopped');
            }

            return $pending->getFuture();
        }, 'wait');
        $model = new ScriptedModel([self::batch(['wait', 'one'], ['wait', 'two'])]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));

        $result = $agent->invoke('start both');
        self::assertSame(['one', 'two'], $started);
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertSame('stopped', $result->text());
        self::assertSame(['error', 'error'], array_column($agent->messages()[2]->content, 'status'));
        self::assertSame(1, $model->calls);
    }

    public function testClosingAStreamCancelsAwaitingToolsAndRunsBatchCleanup(): void
    {
        $pending = new DeferredFuture();
        $slow = FunctionTool::fromCallable(static fn (): Future => $pending->getFuture(), 'slow');
        $fast = FunctionTool::fromCallable(static fn (): string => 'fast', 'fast');
        $model = new ScriptedModel([self::batch(['slow', 's'], ['fast', 'f']), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$slow, $fast]));
        $cleanupCalls = 0;
        $agent->addHook(AfterToolsEvent::class, static function () use (&$cleanupCalls): void {
            $cleanupCalls++;
        });

        $stream = $agent->stream('start both');
        foreach ($stream as $event) {
            if ($event instanceof AgentEvent && $event->type === 'toolResult') {
                break;
            }
        }
        self::assertTrue($agent->isInvoking());
        unset($stream);

        self::assertFalse($agent->isInvoking());
        self::assertSame(1, $cleanupCalls);
        self::assertSame(1, $model->calls);
    }

    public function testClosingAStreamCancelsAnAwaitingHookBeforeItsToolCanStart(): void
    {
        $pending = new DeferredFuture();
        $slowCalls = 0;
        $slow = FunctionTool::fromCallable(static function () use (&$slowCalls): string {
            $slowCalls++;

            return 'slow';
        }, 'slow');
        $fast = FunctionTool::fromCallable(static fn (): string => 'fast', 'fast');
        $model = new ScriptedModel([self::batch(['slow', 's'], ['fast', 'f']), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$slow, $fast]));
        $agent->addHook(BeforeToolCallEvent::class, static fn (BeforeToolCallEvent $event): ?Future =>
            $event->toolUse->name === 'slow' ? $pending->getFuture() : null);

        $stream = $agent->stream('start both');
        foreach ($stream as $event) {
            if ($event instanceof AgentEvent && $event->type === 'toolResult') {
                break;
            }
        }
        unset($stream);
        $pending->complete();

        self::assertFalse($agent->isInvoking());
        self::assertSame(0, $slowCalls);
        self::assertSame(1, $model->calls);
    }

    public function testCancellingASingleToolWhileItsAsyncHookIsWaiting(): void
    {
        $entered = new DeferredFuture();
        $pending = new DeferredFuture();
        $calls = 0;
        $tool = FunctionTool::fromCallable(static function () use (&$calls): string {
            $calls++;

            return 'ran';
        }, 'run');
        $model = new ScriptedModel([self::batch(['run', 'r']), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));
        $agent->addHook(BeforeToolCallEvent::class, static function () use ($entered, $pending): Future {
            $entered->complete();

            return $pending->getFuture();
        });
        $invocation = async(static fn () => $agent->invoke('start'));
        $timeout = new TimeoutCancellation(1);
        try {
            $entered->getFuture()->await($timeout);
            $agent->cancel('stopped');
            $result = $invocation->await($timeout);
        } finally {
            $pending->complete();
        }

        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertSame('stopped', $result->text());
        self::assertSame(0, $calls);
        self::assertSame(1, $model->calls);
    }

    public function testCleanupFailurePreservesPendingApprovalAndCompletedSibling(): void
    {
        $approve = FunctionTool::fromCallable(static fn (ToolContext $context): mixed => $context->interrupt('confirm'), 'approve');
        $saveCalls = 0;
        $save = FunctionTool::fromCallable(static function () use (&$saveCalls): string {
            $saveCalls++;

            return 'saved';
        }, 'save');
        $model = new ScriptedModel([self::batch(['approve', 'a'], ['save', 'b']), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$approve, $save]));
        $agent->addHook(AfterToolsEvent::class, static function (AfterToolsEvent $event): void {
            if (count($event->message->content) === 1) {
                throw new \RuntimeException('cleanup failed');
            }
        });

        try {
            $agent->invoke('run');
            self::fail('Expected the cleanup hook to fail.');
        } catch (\RuntimeException $error) {
            self::assertSame('cleanup failed', $error->getMessage());
        }

        self::assertTrue($agent->isInterrupted());
        self::assertCount(1, $agent->interrupts());
        self::assertSame('done', $agent->resume([$agent->interrupts()[0]->id => true])->text());
        self::assertSame(1, $saveCalls);
        self::assertSame(['a', 'b'], array_column($agent->messages()[2]->content, 'toolUseId'));
    }

    public function testRenamingAToolInAHookUsesTheNewToolAndKeepsTheOriginalCallId(): void
    {
        $first = FunctionTool::fromCallable(static fn (): string => 'wrong tool', 'first');
        $other = FunctionTool::fromCallable(static fn (string $name): string => 'hello ' . $name, 'other');
        $model = new ScriptedModel([self::batch(['first', 'original']), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$first, $other]));
        $agent->addHook(BeforeToolCallEvent::class, static function (BeforeToolCallEvent $event): void {
            $event->toolUse = new ToolUseBlock('other', 'wrong-id', ['name' => 'reader']);
        });

        self::assertSame('done', $agent->invoke('run')->text());
        $content = $agent->messages()[2]->content[0]->toArray();
        self::assertSame('original', $content['toolResult']['toolUseId']);
        self::assertSame([['text' => 'hello reader']], $content['toolResult']['content']);
    }

    /**
     * @param array{string, string} $firstTool
     * @param array{string, string} ...$moreTools
     * @return list<ModelStreamEvent>
     */
    private static function batch(array $firstTool, array ...$moreTools): array
    {
        $first = Events::toolUse($firstTool[0], $firstTool[1], '{}');
        $events = array_slice($first, 0, 4);
        foreach ($moreTools as [$name, $id]) {
            $events = [...$events, ...array_slice(Events::toolUse($name, $id, '{}'), 1, 3)];
        }

        return [...$events, $first[4]];
    }
}
