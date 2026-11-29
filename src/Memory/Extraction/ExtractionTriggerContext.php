<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Strands\Agent\Agent;
use Strands\Hooks\AfterInvocationEvent;

/**
 * Context handed to ExtractionTrigger::attach().
 *
 * Agent hooks and a callback that schedules unsaved messages for extraction.
 */
final readonly class ExtractionTriggerContext
{
    /** @param \Closure(?AfterInvocationEvent=): void $fire */
    public function __construct(public Agent $agent, public \Closure $fire)
    {
    }
}
