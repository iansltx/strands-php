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

    /**
     * Preserve a new stream's scopes across each suspension while callers run with their own scopes.
     *
     * @internal
     * @template TKey
     * @template TValue
     * @template TSend
     * @template TReturn
     * @param \Generator<TKey, TValue, TSend, TReturn> $stream
     * @return \Generator<TKey, TValue, TSend, TReturn>
     */
    public static function isolateStream(\Generator $stream): \Generator
    {
        $inside = self::stack();
        $started = false;
        $sent = null;
        $thrown = null;
        try {
            while (true) {
                $outside = self::stack();
                self::store($inside);
                try {
                    if (!$started) {
                        $started = true;
                    } elseif ($thrown !== null) {
                        $stream->throw($thrown);
                        $thrown = null;
                    } else {
                        $stream->send($sent);
                    }
                    if (!$stream->valid()) {
                        return $stream->getReturn();
                    }
                    $key = $stream->key();
                    $event = $stream->current();
                } finally {
                    $inside = self::stack();
                    self::store($outside);
                }
                try {
                    $sent = yield from self::suspend($key, $event);
                } catch (\Throwable $error) {
                    $thrown = $error;
                }
            }
        } finally {
            $outside = self::stack();
            self::store($inside);
            try {
                // Early closure can execute the source generator's cleanup hooks.
                unset($stream);
            } finally {
                self::store($outside);
            }
        }
    }

    /**
     * @template TKey
     * @template TValue
     * @param TKey $key
     * @param TValue $event
     * @return \Generator<TKey, TValue, mixed, mixed>
     * @throws \Throwable An exception injected by the stream consumer.
     * @phpstan-ignore throws.unusedType (Generator::throw injects the exception at the suspended yield.)
     */
    private static function suspend(mixed $key, mixed $event): \Generator
    {
        return yield $key => $event;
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
