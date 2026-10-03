<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

/**
 * Controls when a store's ExtractionConfig runs.
 *
 * A trigger is a self-attaching value object: attach() wires the agent hooks it
 * needs and calls ExtractionTriggerContext::$fire when extraction should happen.
 * Implement this interface for custom triggering logic. A trigger that never
 * fires never extracts; for a guaranteed final write, use
 * MemoryManager::flush().
 */
interface ExtractionTrigger
{
    /**
     * A stable identifier for this trigger kind, used in logging and tests.
     */
    public function name(): string;

    /**
     * Wire this trigger into the agent lifecycle.
     *
     * Called once per store during MemoryManager initialization. Register hooks
     * on $context->agent and call $context->fire when extraction should run.
     */
    public function attach(ExtractionTriggerContext $context): void;
}
