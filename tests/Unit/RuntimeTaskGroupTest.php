<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use LogicException;
use OverflowException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Strands\Runtime\AggregateException;
use Strands\Runtime\TaskGroup;
use Strands\Runtime\TaskPool;

use function Amp\delay;

final class RuntimeTaskGroupTest extends TestCase
{
    public function testTasksShareTheLoopAndRunWithinCapacity(): void
    {
        $steps = [];
        $release = new DeferredFuture();
        $pool = new TaskPool(concurrency: 1, pendingCapacity: 1);
        $first = $pool->spawn(static function (Cancellation $cancellation) use (&$steps, $release): string {
            $steps[] = 'first started';
            $release->getFuture()->await($cancellation);
            $steps[] = 'first finished';

            return 'first';
        });
        $second = $pool->spawn(static function () use (&$steps): string {
            $steps[] = 'second started';

            return 'second';
        });
        try {
            $pool->spawn(static fn(): string => 'not admitted');
            self::fail('Exceeded the admission limit.');
        } catch (OverflowException) {
            self::assertCount(2, $pool);
        }

        delay(0);
        self::assertSame(['first started'], $steps);
        $release->complete();
        $pool->join();
        self::assertSame(['first started', 'first finished', 'second started'], $steps);
        self::assertSame('first', $first->await());
        self::assertSame('second', $second->await());
        $pool->close();
        $pool->close();
        self::assertCount(0, $pool);
    }

    public function testAChildFailureCancelsAndJoinsSiblingsBeforeReturning(): void
    {
        $group = new TaskGroup(concurrency: 2);
        $failure = new RuntimeException('child failed');
        $siblingCleanedUp = false;

        try {
            $group->run(static function (
                TaskGroup $group,
                Cancellation $cancellation,
            ) use (
                $failure,
                &$siblingCleanedUp,
            ): void {
                $group->spawn(static function (Cancellation $cancellation) use (&$siblingCleanedUp): void {
                    try {
                        delay(60, cancellation: $cancellation);
                    } finally {
                        $siblingCleanedUp = true;
                    }
                });
                $group->spawn(static fn() => throw $failure);
                delay(60, cancellation: $cancellation);
            });
            self::fail('Expected the original child failure.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
            self::assertTrue($siblingCleanedUp);
        }

        self::assertSame(42, $group->run(static fn(): int => 42));
    }

    public function testBodyAndCleanupFailuresAreBothRetained(): void
    {
        $bodyError = new LogicException('body failed');
        $cleanupError = new RuntimeException('cleanup failed');
        try {
            (new TaskGroup())->run(static function (TaskGroup $group) use ($bodyError, $cleanupError): void {
                $group->spawn(static function (Cancellation $cancellation) use ($cleanupError): void {
                    try {
                        delay(60, cancellation: $cancellation);
                    } finally {
                        throw $cleanupError;
                    }
                });
                delay(0);
                throw $bodyError;
            });
            self::fail('Expected both failures.');
        } catch (AggregateException $error) {
            self::assertSame([$bodyError, $cleanupError], $error->errors);
        }
    }

    public function testParentCancellationIsPropagated(): void
    {
        $parent = new DeferredCancellation();
        $parent->cancel();

        $this->expectException(CancelledException::class);
        (new TaskGroup())->run(static function (): void {
            self::fail('Cancelled scopes cannot start.');
        }, $parent->getCancellation());
    }
}
