<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\CancellationToken;
use Strands\Agent\InvokeOptions;
use Strands\Agent\SequentialToolExecutor;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Exceptions\ModelException;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

use function Amp\async;

final class UpstreamAgentCancellationTest extends TestCase
{
    public function testAlreadyCancelledSignalSkipsModelAndFreshCallGetsNewSignal(): void
    {
        $token = new CancellationToken();
        $token->cancel();
        $model = new ScriptedModel([Events::text('done')]);
        $agent = new Agent(new AgentConfig($model));
        $result = $agent->invoke('work', new InvokeOptions(cancellationSignal: $token));
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertSame(0, $model->calls);
        self::assertTrue($result->cancelSignalSet);
        self::assertFalse($agent->isCancelled());
        self::assertTrue($token->isCancelled());
        self::assertNull($agent->currentCancellationSignal());
        self::assertSame('done', $agent->invoke('next')->text());
        self::assertFalse($agent->isCancelled());
    }

    public function testToolReceivesCompositeSignalAndStopsNextTurn(): void
    {
        $token = new CancellationToken();
        $model = new ScriptedModel([Events::toolUse('cancel', 'one', '{}')]);
        $tool = new FunctionTool('cancel', 'Cancel.', ['type' => 'object'], static function (
            array $input,
            ToolContext $context,
        ) use ($token): string {
            self::assertNotNull($context->cancellationSignal);
            self::assertFalse($context->cancellationSignal->isCancelled());
            $token->cancel();
            self::assertTrue($context->cancellationSignal->isCancelled());
            return 'cancelled';
        });
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));
        self::assertSame(StopReason::Cancelled, $agent->invoke('work', new InvokeOptions(cancellationSignal: $token))->stopReason);
        self::assertSame(1, $model->calls);
        self::assertCount(3, $agent->messages());
    }

    public function testAgentCancellationIsVisibleToToolsAndCancelsRemainingBatch(): void
    {
        $first = Events::toolUse('cancel', 'one', '{}');
        $second = Events::toolUse('cancel', 'two', '{}');
        $batch = array_merge(array_slice($first, 0, 4), array_slice($second, 1, 3), array_slice($first, 4));
        $calls = 0;
        $tool = new FunctionTool('cancel', 'Cancel.', ['type' => 'object'], static function (
            array $input,
            ToolContext $context,
        ) use (&$calls): string {
            $calls++;
            $context->agent->cancel();
            self::assertNotNull($context->cancellationSignal);
            self::assertTrue($context->cancellationSignal->isCancelled());
            return 'cancelled';
        });
        $agent = new Agent(new AgentConfig(new ScriptedModel([$batch]), tools: [$tool], toolExecutor: new SequentialToolExecutor()));
        $result = $agent->invoke('work');
        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertSame(1, $calls);
        self::assertCount(2, $result->lastMessage->toolUses());
        $toolResults = $result->messages[2]->content;
        self::assertCount(2, $toolResults);
        self::assertSame('Tool execution cancelled', $toolResults[1]->toArray()['toolResult']['content'][0]['text']);
        self::assertTrue($result->cancelSignalSet);
        self::assertFalse($agent->isCancelled());
    }

    #[DataProvider('hookCancellationReasons')]
    public function testCancellationWhileABeforeToolHookWaitsPreventsTheToolFromStarting(string|false $hookReason): void
    {
        $entered = new DeferredFuture();
        $release = new DeferredFuture();
        $calls = 0;
        $tool = FunctionTool::fromCallable(static function () use (&$calls): string {
            $calls++;
            return 'tool ran';
        }, 'work');
        $model = new ScriptedModel([Events::toolUse('work', 'one', '{}')]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event) use ($entered, $release, $hookReason): void {
            self::assertInstanceOf(BeforeToolCallEvent::class, $event);
            $entered->complete();
            $release->getFuture()->await();
            $event->cancel = $hookReason;
        });
        $reason = null;
        $agent->addHook(AfterToolCallEvent::class, static function (object $event) use (&$reason): void {
            self::assertInstanceOf(AfterToolCallEvent::class, $event);
            $reason = $event->cancelMessage;
            self::assertNull($event->duration);
        });
        $invocation = async(static fn () => $agent->invoke('begin'));
        $timeout = new TimeoutCancellation(2);
        try {
            $entered->getFuture()->await($timeout);
            $agent->cancel();
        } finally {
            $release->complete();
        }

        $result = $invocation->await($timeout);

        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertSame(0, $calls);
        self::assertSame($hookReason ?: 'Tool execution cancelled', $reason);
    }

    /** @return iterable<string, array{string|false}> */
    public static function hookCancellationReasons(): iterable
    {
        yield 'signal' => [false];
        yield 'explicit reason' => ['Tool declined by hook.'];
    }

    public function testCleanupFailureIsNotDispatchedAgain(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])));
        $calls = 0;
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$calls): void {
            $calls++;
            throw new \RuntimeException('cleanup failed');
        });
        try {
            $agent->invoke('work');
            self::fail('Expected failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame('cleanup failed', $exception->getMessage());
        }
        self::assertSame(1, $calls);
    }

    public function testTerminalModelFailureDispatchesCleanupWithOriginalError(): void
    {
        $failure = new ModelException('failed');
        $model = new class ($failure) extends Model {
            public function __construct(private readonly ModelException $failure)
            {
                parent::__construct();
            }

            /**
             * @param list<Message> $messages
             * @return iterable<ModelStreamEvent>
             */
            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                throw $this->failure;
            }
        };
        $agent = new Agent(new AgentConfig($model, retryStrategy: null));
        $cleanups = [];
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$cleanups): void {
            self::assertInstanceOf(AfterInvocationEvent::class, $event);
            $cleanups[] = $event->error;
            self::assertNull($event->result);
        });
        try {
            $agent->invoke('work');
            self::fail('Expected failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }
        self::assertSame([$failure], $cleanups);
    }

    public function testAbandonedStreamRunsCleanupOnceAndReleasesInvocationLock(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])));
        $cleanups = 0;
        $agent->addHook(AfterInvocationEvent::class, static function (object $event) use (&$cleanups): void {
            $cleanups++;
        });
        $stream = $agent->stream('work');
        $stream->rewind();
        unset($stream);
        self::assertSame(1, $cleanups);
        self::assertSame('done', $agent->invoke('next')->text());
        self::assertSame(2, $cleanups);
    }
}
