<?php

declare(strict_types=1);

namespace Strands\Telemetry;

/** Execution-local context. Callers must detach scopes in finally blocks. */
final class CurrentContext
{
    /** @var list<TelemetryScope> */
    private static array $main = [];

    /** @var \WeakMap<object, list<TelemetryScope>>|null */
    private static ?\WeakMap $fibers = null;

    public static function current(): ?TelemetryContext
    {
        $stack = self::stack();
        while ($stack !== [] && !$stack[array_key_last($stack)]->isActive()) {
            array_pop($stack);
        }
        self::store($stack);

        return $stack === [] ? null : $stack[array_key_last($stack)]->context;
    }

    public static function activate(?TelemetryContext $context): TelemetryScope
    {
        self::current();
        $stack = self::stack();
        $scope = new TelemetryScope($context);
        $stack[] = $scope;
        self::store($stack);

        return $scope;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function run(?TelemetryContext $context, callable $callback): mixed
    {
        $scope = self::activate($context);
        try {
            return $callback();
        } finally {
            $scope->detach();
            self::current();
        }
    }

    /** @return list<TelemetryScope> */
    private static function stack(): array
    {
        $fiber = \Fiber::getCurrent();
        return $fiber === null ? self::$main : (self::$fibers[$fiber] ?? []);
    }

    /** @param list<TelemetryScope> $stack */
    private static function store(array $stack): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            self::$main = $stack;
        } else {
            self::$fibers ??= new \WeakMap();
            self::$fibers[$fiber] = $stack;
        }
    }
}
