<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Messages\SummaryBlock;

final readonly class SummarizeResult
{
    /** @param list<SummaryBlock> $content */
    public function __construct(public array $content = [], public ?Usage $usage = null)
    {
    }
}
