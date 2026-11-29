<?php

declare(strict_types=1);

namespace Strands\Runtime;

use Amp\Cancellation;
use Fiber;
use WeakMap;

/** @internal Provides the current task's cancellation to transports called within that task. */
final class CancellationScope
{
    private static ?Cancellation $main = null;

    /** @var WeakMap<object, Cancellation>|null */
    private static ?WeakMap $fibers = null;

    public static function current(): ?Cancellation
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? self::$main : (self::$fibers[$fiber] ?? null);
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function run(Cancellation $signal, callable $operation): mixed
    {
        $fiber = Fiber::getCurrent();
        $previous = self::current();
        self::store($fiber, $signal);
        try {
            return $operation();
        } finally {
            self::store($fiber, $previous);
        }
    }

    /** @param Fiber<*, *, *, *>|null $fiber */
    private static function store(?Fiber $fiber, ?Cancellation $signal): void
    {
        if ($fiber === null) {
            self::$main = $signal;
        } elseif ($signal === null) {
            if (self::$fibers !== null) {
                unset(self::$fibers[$fiber]);
            }
        } else {
            self::$fibers ??= new WeakMap();
            self::$fibers[$fiber] = $signal;
        }
    }
}
