<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Strands\Agent\InvocationContext;
use Strands\Models\Model;

/**
 * Context passed to Extractor::extract().
 *
 * The agent's auxiliary model (falling back to its main model), resolved when
 * extraction is attached. An extractor's explicitly configured model takes precedence.
 */
final readonly class ExtractorContext
{
    public function __construct(
        public ?Model $defaultModel = null,
        public ?InvocationContext $invocationContext = null,
    ) {
    }
}
