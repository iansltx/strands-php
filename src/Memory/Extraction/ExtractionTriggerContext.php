<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Strands\Agent\Agent;

/**
 * Context handed to ExtractionTrigger::attach().
 *
 * Agent hooks the trigger attaches to, and the callback that saves the store's
 * unsaved messages now. Extraction runs synchronously against the buffered
 * messages in this port; failures are swallowed so the agent loop never breaks.
 * To await completion, see MemoryManager::flush().
 */
final readonly class ExtractionTriggerContext
{
    /** @param \Closure(): void $fire */
    public function __construct(public Agent $agent, public \Closure $fire)
    {
    }
}
