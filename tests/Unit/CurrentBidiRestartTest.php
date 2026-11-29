<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\Cancellation;
use Amp\DeferredFuture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\Hooks\BidiAfterConnectionRestartEvent;
use Strands\Bidi\Hooks\BidiBeforeConnectionRestartEvent;
use Strands\Bidi\Models\ConnectionConfig;
use Strands\Bidi\Models\ConnectionTimeoutError;
use Strands\Bidi\Models\RestartableBidiModel;
use Strands\Bidi\Types\BidiConnectionRestartEvent;
use Strands\Bidi\Types\BidiConnectionStartEvent;
use Strands\Bidi\Types\BidiConnectionWarningEvent;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Bidi\Types\BidiResponseStartEvent;
use Strands\Bidi\Types\BidiResponseStopEvent;
use Strands\Bidi\Types\BidiTextDeltaEvent;
use Strands\Bidi\Types\BidiTextStartEvent;
use Strands\Bidi\Types\BidiTextStopEvent;
use Strands\Messages\Message;
use Strands\Session\SnapshotSessionManager;
use Strands\Storage\InMemoryStorage;

use function Amp\delay;

final class CurrentBidiRestartTest extends TestCase
{
    public function testScheduledRestartWarnsAndSavesTheCompletedTurnBeforeSwapping(): void
    {
        $allowResponse = new DeferredFuture();
        $manager = new SnapshotSessionManager('restart', new InMemoryStorage());
        $reads = 0;
        $model = $this->createMock(RestartableBidiModel::class);
        $model->method('connectionConfig')->willReturn(new ConnectionConfig(0.01, warningLeadSeconds: 0.0));
        $model->expects(self::exactly(2))->method('receive')->willReturnCallback(static function (?Cancellation $cancellation) use (
            &$reads,
            $allowResponse,
        ): iterable {
            if (++$reads > 1) {
                yield new BidiConnectionStartEvent('second', 'test');
                return;
            }
            yield new BidiConnectionStartEvent('first', 'test');
            yield new BidiResponseStartEvent('answer');
            yield new BidiTextStartEvent('text');
            yield new BidiTextDeltaEvent('Completed response', 'text');
            $allowResponse->getFuture()->await($cancellation);
            yield new BidiTextStopEvent('text');
            yield new BidiResponseStopEvent('answer');
            new DeferredFuture()->getFuture()->await($cancellation);
        });
        $model->expects(self::once())->method('restart')->willReturnCallback(static function (
            ?string $prompt,
            array $tools,
            array $messages,
        ) use ($manager): void {
            $snapshot = $manager->load('restart', '__latest__');
            self::assertSame('Completed response', $snapshot->messages[0]->text());
            self::assertSame('Completed response', $messages[0]->text());
        });
        $agent = new BidiAgent($model, sessionManager: $manager);
        $hooks = [];
        $agent->addHook(BidiBeforeConnectionRestartEvent::class, static function (object $event) use (&$hooks): void {
            self::assertInstanceOf(BidiBeforeConnectionRestartEvent::class, $event);
            $hooks[] = $event->restart->reason;
        });
        $agent->addHook(BidiAfterConnectionRestartEvent::class, static function (object $event) use (&$hooks): void {
            self::assertInstanceOf(BidiAfterConnectionRestartEvent::class, $event);
            $hooks[] = $event->error;
        });

        $agent->start();
        $events = [];
        try {
            foreach ($agent->receive() as $event) {
                $events[] = $event;
                if ($event instanceof BidiConnectionWarningEvent) {
                    delay(0);
                    self::assertSame(1, $reads);
                    self::assertSame([], $hooks);
                    $allowResponse->complete(null);
                }
            }
        } finally {
            $agent->stop();
        }

        $positions = array_map(static fn (BidiOutputEvent $event): string => $event->type(), $events);
        $restartedAt = array_search(BidiConnectionRestartEvent::TYPE, $positions, true);
        $finishedAt = array_search(BidiResponseStopEvent::TYPE, $positions, true);
        self::assertIsInt($restartedAt);
        self::assertIsInt($finishedAt);
        self::assertLessThan($restartedAt, $finishedAt);
        $restarts = array_values(array_filter($events, static fn (BidiOutputEvent $event): bool => $event instanceof BidiConnectionRestartEvent));
        self::assertCount(1, $restarts);
        self::assertFalse($restarts[0]->turnInterrupted);
        self::assertSame(['scheduled', null], $hooks);
        $last = end($events);
        self::assertInstanceOf(BidiConnectionStartEvent::class, $last);
        self::assertSame('second', $last->connectionId);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTimeoutRecoveryRespectsConnectionPolicy(bool $automatic): void
    {
        $reads = 0;
        $timeout = new ConnectionTimeoutError('provider expired');
        $model = $this->createMock(RestartableBidiModel::class);
        $model->method('connectionConfig')->willReturn(new ConnectionConfig(autoRestart: $automatic));
        $model->expects(self::exactly($automatic ? 2 : 1))->method('receive')->willReturnCallback(static function () use (
            &$reads,
            $timeout,
        ): iterable {
            if (++$reads === 1) {
                yield new BidiResponseStartEvent('unfinished');
                throw $timeout;
            }
            yield new BidiConnectionStartEvent('resumed', 'test');
        });
        $model->expects($automatic ? self::once() : self::never())->method('restart');
        $agent = new BidiAgent($model, messages: [Message::user('test')]);
        $agent->start();
        try {
            if (!$automatic) {
                $this->expectExceptionObject($timeout);
                iterator_to_array($agent->receive());
                return;
            }
            $events = iterator_to_array($agent->receive(), false);
            self::assertInstanceOf(BidiConnectionRestartEvent::class, $events[1]);
            self::assertSame('timeout', $events[1]->reason);
            self::assertTrue($events[1]->turnInterrupted);
            self::assertSame($timeout, $events[1]->timeoutError);
            self::assertInstanceOf(BidiConnectionStartEvent::class, $events[2]);
        } finally {
            $agent->stop();
        }
    }
}
