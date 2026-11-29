<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Agent\Agent;
use Strands\Messages\Message;
use Strands\Tools\ToolSpec;

/**
 * Mutable state shared by every strategy during a single pipeline run.
 *
 * Strategies may reassign, splice, or replace entries in $messages; the
 * context manager persists the final list back onto the agent once the
 * pipeline completes. Utilization is recomputed after each strategy that
 * reports it made changes.
 */
final class ContextState
{
    /**
     * @param list<Message> $messages
     * @param list<ToolSpec>|null $toolSpecs
     */
    public function __construct(
        public array $messages,
        public readonly Agent $agent,
        public float $utilization,
        public bool $overflow = false,
        public ?Stash $stash = null,
        public readonly ?array $toolSpecs = null,
    ) {
    }
}
