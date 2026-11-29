<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Agent\Agent;
use Strands\Messages\Message;
use Strands\Models\StreamOptions;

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
    public ?Archive $archive;

    /** @deprecated Use archive. */
    public ?Archive $stash;

    /**
     * @param list<Message> $messages
     */
    public function __construct(
        public array $messages,
        public readonly Agent $agent,
        public float $utilization,
        public bool $overflow = false,
        ?Archive $stash = null,
        public readonly ?StreamOptions $modelOptions = null,
        ?Archive $archive = null,
    ) {
        $this->archive = $archive ?? $stash;
        $this->stash =& $this->archive;
    }

    public function __clone()
    {
        $archive = $this->archive;
        unset($this->archive, $this->stash);
        $this->archive = $archive;
        $this->stash =& $this->archive;
    }
}
