<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Memory\Extraction\ExtractionTrigger;
use Strands\Memory\Extraction\ExtractionTriggerContext;

/**
 * A trigger that never wires anything; the coordinator never calls attach
 * (triggers are attached by the manager), so a no-op satisfies an
 * ExtractionConfig trigger without pulling in agent wiring.
 */
final class UpstreamNoopExtractionTrigger implements ExtractionTrigger
{
    public function name(): string
    {
        return 'noop';
    }

    public function attach(ExtractionTriggerContext $context): void
    {
        unset($context);
    }
}
