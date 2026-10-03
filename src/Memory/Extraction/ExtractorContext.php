<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Strands\Models\Model;

/**
 * Context passed to Extractor::extract().
 *
 * The agent's model, supplied so an extractor can default to it.
 */
final readonly class ExtractorContext
{
    public function __construct(public ?Model $defaultModel = null)
    {
    }
}
