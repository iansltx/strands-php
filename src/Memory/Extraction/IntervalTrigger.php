<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\HookOrder;

/**
 * Runs extraction every $turns agent invocations.
 *
 * A controllable middle ground: the high-water mark still picks up the skipped
 * turns when the trigger fires.
 */
final class IntervalTrigger implements ExtractionTrigger
{
    public function __construct(public readonly int $turns)
    {
        if ($turns < 1) {
            throw new \InvalidArgumentException('IntervalTrigger: turns must be a positive integer, got ' . $turns);
        }
    }

    public function name(): string
    {
        return 'interval';
    }

    /**
     * Register an after-invocation callback that fires every $turns turns.
     *
     * Each attach creates a fresh closure counter, so one trigger instance
     * shared across stores keeps an independent count per attachment.
     */
    public function attach(ExtractionTriggerContext $context): void
    {
        $turns = $this->turns;
        $count = 0;
        $context->agent->addHook(
            AfterInvocationEvent::class,
            static function (object $event) use ($context, $turns, &$count): void {
                if (!$event instanceof AfterInvocationEvent) {
                    return;
                }
                $count++;
                if ($count % $turns === 0) {
                    ($context->fire)($event);
                }
            },
            HookOrder::SDK_LAST,
        );
    }
}
