<?php

declare(strict_types=1);

namespace Strands\Middleware;

use Generator;

/**
 * Registry that stores middleware handlers keyed by stage tokens and composes them into chains.
 *
 * Port of strands-python's ``_middleware/registry.py`` with one structural adaptation: a
 * PHP stage terminal is ``callable(mixed $context): Generator`` that yields stage events and
 * RETURNS the stage result via ``Generator::getReturn()`` (generator returns propagate
 * through `yield from` when delegated with an explicit ``return``), whereas Python async
 * generators cannot return values and use "the last yielded event IS the result".
 * Consequently:
 *
 * - Every built-in layer and adapter propagates the delegated generator's return with an
 *   explicit ``return yield from ...``, keeping the composed chain's ``getReturn()`` equal
 *   to the (handler-transformed) stage result on every phase combination.
 * - The upstream ``InterruptControlEvent`` buffering branch (recognizing an interrupt event
 *   mid-stream so the Output adapter neither transforms nor mispositions the result) has NO
 *   PHP equivalent: PHP stage streams contain no interrupt-control events — a halted stage
 *   stops by throwing (e.g. {@see \Strands\Interrupt\InterruptException}), which propagates
 *   through the composed chain naturally.
 * - Unlike Python's ``aclose()`` bookkeeping, PHP generators close themselves (running any
 *   ``finally`` blocks) on destruction, so the composed chain needs no try/finally hygiene.
 *
 * Handler contracts (PHP):
 * - Input handlers: ``callable(mixed $context): mixed`` — pure, synchronous context
 *   transforms registered via {@see MiddlewareStage::input()} (upstream awaits awaitables;
 *   there is nothing to await here).
 * - Wrap handlers: ``callable(mixed $context, callable $next): Generator`` — receive the
 *   context and a ``$next`` generator-producing callable, may yield/filter/inject events,
 *   short-circuit, and transform the chained return value. A pass-through wrap handler must
 *   propagate the delegated return explicitly (``return yield from $next($context);``) — a
 *   generator's implicit return value is ``null``, which would swallow the stage result.
 * - Output handlers: ``callable(MiddlewareResult $result): MiddlewareResult`` — receive and
 *   return the stage RESULT (the terminal's return value), never the streamed events.
 */
final class MiddlewareRegistry
{
    /** @var array<string, list<array{phase: MiddlewarePhase, handler: callable}>> */
    private array $handlers = [];

    /**
     * Register middleware for a stage or phase sub-token.
     *
     * Passing a bare {@see MiddlewareStage} registers the handler for the Wrap phase
     * (upstream parity). Input handlers are adapted into wrap-shaped layers: the adapted
     * layer invokes the handler synchronously with the context and delegates the remaining
     * chain to the transformed context, propagating the delegated return so the terminal's
     * stage result survives input-only chains. Output handlers are adapted so the layer
     * unwraps the chain's return value into a {@see MiddlewareResult}, passes it through the
     * handler, re-wraps (validating the wrapper type), and returns the unpacked value so the
     * chain's ``getReturn()`` carries the final transformed result.
     *
     * @param callable $handler Handler shape depends on the phase:
     *   Input — ``callable(mixed $context): mixed``;
     *   Output — ``callable(MiddlewareResult $result): MiddlewareResult``;
     *   Wrap — ``callable(mixed $context, callable $next): Generator``.
     */
    public function addMiddleware(
        MiddlewareStage|MiddlewareInputPhase|MiddlewareWrapPhase|MiddlewareOutputPhase $stageOrPhase,
        callable $handler,
    ): void {
        if ($stageOrPhase instanceof MiddlewareInputPhase) {
            $this->add($stageOrPhase->stage, MiddlewarePhase::Input, $this->adaptInputHandler($handler));

            return;
        }

        if ($stageOrPhase instanceof MiddlewareOutputPhase) {
            $this->add($stageOrPhase->stage, MiddlewarePhase::Output, $this->adaptOutputHandler($handler));

            return;
        }

        if ($stageOrPhase instanceof MiddlewareWrapPhase) {
            $this->add($stageOrPhase->stage, MiddlewarePhase::Wrap, $handler);

            return;
        }

        $this->add($stageOrPhase, MiddlewarePhase::Wrap, $handler);
    }

    /**
     * Whether any handler is registered for the stage.
     *
     * The agent consults this to keep the middleware-free call paths byte-for-byte
     * identical to the pre-middleware implementation (no context objects are built, no
     * snapshots are taken), which is also the zero-overhead fast path upstream's
     * {@see compose()} takes.
     */
    public function hasHandlers(MiddlewareStage $stage): bool
    {
        return ($this->handlers[$stage->name] ?? []) !== [];
    }

    /**
     * Compose all registered handlers for a stage into a single chain.
     *
     * Returns the terminal directly when no handlers are registered (zero-overhead fast
     * path). Otherwise handlers are ordered input (0), output (1), wrap (2), stably by
     * registration within each phase (bucket ordering keeps registration order), and the
     * onion is built from the last handler to the first, so at execution time input handlers
     * run outermost-first, output handlers transform the chain's return value inner-first
     * (the last registered output handler is innermost), and wrap handlers wrap the terminal
     * with reverse-registration order (the last registered wrap handler is closest to the
     * terminal).
     *
     * Composed layers validate at run time that every handler returns a ``Generator``; the
     * chain propagates generator returns, so the final ``getReturn()`` is the stage result.
     *
     * @param callable(mixed): Generator $terminal The stage terminal — yields events and
     *   returns the stage result.
     *
     * @return callable(mixed): Generator The composed chain callable, or the untouched
     *   terminal when the stage has no registered handlers. Note: when the fast path
     *   applies, the returned callable is the terminal itself.
     */
    public function compose(MiddlewareStage $stage, callable $terminal): callable
    {
        $tagged = $this->handlers[$stage->name] ?? [];
        if ($tagged === []) {
            return $terminal;
        }

        /** @var array<int, list<array{phase: MiddlewarePhase, handler: callable}>> $buckets */
        $buckets = [
            0 => [],
            1 => [],
            2 => [],
        ];

        foreach ($tagged as $taggedHandler) {
            $buckets[$taggedHandler['phase']->order()][] = $taggedHandler;
        }

        $sorted = array_merge(
            $buckets[MiddlewarePhase::Input->order()],
            $buckets[MiddlewarePhase::Output->order()],
            $buckets[MiddlewarePhase::Wrap->order()],
        );

        $chain = $terminal;
        for ($index = count($sorted) - 1; $index >= 0; $index--) {
            $chain = $this->layer($sorted[$index]['handler'], $chain);
        }

        return $chain;
    }

    /**
     * Compose and invoke the middleware chain for a stage.
     *
     * Returns a generator that streams the stage's events and, once fully consumed, RETURNs
     * the terminal's (possibly handler-transformed) stage result, so ``getReturn()`` on the
     * returned generator carries that result — the same contract as upstream ``invoke``,
     * adapted to PHP's generator-return result encoding.
     *
     * Iteration is lazy (like upstream): nothing runs until the returned generator is
     * consumed, and exceptions raised by the terminal or a handler (e.g. an interrupt
     * halting the stage) propagate to the consumer while iterating.
     *
     * @param callable(mixed): Generator $terminal The stage terminal — yields events and
     *   returns the stage result.
     */
    public function invoke(MiddlewareStage $stage, mixed $context, callable $terminal): Generator
    {
        $chain = $this->compose($stage, $terminal);
        $generator = $chain($context);
        if (!$generator instanceof Generator) {
            throw new \TypeError(
                sprintf('Stage terminal must return a Generator, got %s.', get_debug_type($generator)),
            );
        }

        return yield from $generator;
    }

    /**
     * Record a handler under the given stage and phase.
     *
     * @param callable $handler Adapted handler: ``callable(mixed $context, callable $next): Generator``.
     */
    private function add(MiddlewareStage $stage, MiddlewarePhase $phase, callable $handler): void
    {
        $this->handlers[$stage->name] ??= [];
        $this->handlers[$stage->name][] = ['phase' => $phase, 'handler' => $handler];
    }

    /**
     * Adapt an Input handler (a synchronous context transform) into a wrap-shaped layer: the
     * adapted layer invokes the handler with the context and delegates the remaining chain
     * to the transformed context.
     *
     * The adapted layer RETURNS the delegated chain's return value (``$next``'s stage
     * stage result) — upstream's async input adapter has no return-value concept, but with
     * generator-return result encoding a non-propagating ``yield from`` would swallow the
     * stage result for input-only chains.
     *
     * Upstream awaits awaitables returned by input handlers; PHP handlers are synchronous.
     */
    private function adaptInputHandler(callable $handler): callable
    {
        return static function (mixed $context, callable $next) use ($handler): Generator {
            $transformed = $handler($context);

            return yield from $next($transformed);
        };
    }

    /**
     * Adapt an Output handler into a wrap-shaped layer.
     *
     * Output handlers receive and return a {@see MiddlewareResult} wrapping the stage result
     * (the terminal's return value) instead of a positional last event, since PHP stage
     * chains communicate their result via generator return (see the class docblock for the
     * upstream "last event is the result" correspondence and why the interrupt-control
     * buffering branch is absent).
     *
     * The layer captures the return of the delegated chain, runs the wrapped result through
     * the handler (rejecting non-{@see MiddlewareResult} returns), and RETURNs the unpacked
     * value so the chain's final ``getReturn()`` stays the transformed result.
     */
    private function adaptOutputHandler(callable $handler): callable
    {
        return static function (mixed $context, callable $next) use ($handler): Generator {
            $returned = yield from $next($context);
            $result = new MiddlewareResult($returned);
            $transformed = $handler($result);
            if (!$transformed instanceof MiddlewareResult) {
                throw new \TypeError(
                    sprintf(
                        'Output handler must return a MiddlewareResult, got %s',
                        get_debug_type($transformed),
                    ),
                );
            }

            return $transformed->value;
        };
    }

    /**
     * Wrap ``$next`` in a layer that dispatches ``$handler`` with the context and the
     * remaining chain, streaming its generator's events through and RETURNing the handler
     * generator's return value so the composed chain's ``getReturn()`` carries the stage
     * result.
     *
     * No explicit generator closing is needed: PHP closes generators (running any ``finally``
     * blocks) on destruction, unlike Python's ``aclose()`` bookkeeping in the upstream port.
     *
     * @param callable $handler ``callable(mixed $context, callable $next): Generator``.
     * @param callable $next ``callable(mixed $context): Generator`` for the inner chain.
     *
     * @return callable(mixed): Generator
     */
    private function layer(callable $handler, callable $next): callable
    {
        return static function (mixed $context) use ($handler, $next): Generator {
            $generator = $handler($context, $next);
            if (!$generator instanceof Generator) {
                throw new \TypeError(
                    sprintf('Middleware handler must return a Generator, got %s.', get_debug_type($generator)),
                );
            }

            return yield from $generator;
        };
    }
}
