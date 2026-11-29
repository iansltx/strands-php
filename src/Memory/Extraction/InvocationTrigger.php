<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\HookOrder;

/**
 * Runs extraction after every agent invocation.
 *
 * The highest-fidelity option, and the most expensive when an Extractor is
 * configured (a model call per turn).
 */
final class InvocationTrigger implements ExtractionTrigger
{
    public function name(): string
    {
        return 'invocation';
    }

    /**
     * Register an after-invocation callback that fires extraction.
     *
     * Schedules extraction once the invocation has settled.
     */
    public function attach(ExtractionTriggerContext $context): void
    {
        $context->agent->addHook(
            AfterInvocationEvent::class,
            static function (object $event) use ($context): void {
                if ($event instanceof AfterInvocationEvent) {
                    ($context->fire)($event);
                }
            },
            HookOrder::SDK_LAST,
        );
    }
}
