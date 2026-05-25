<?php

declare(strict_types=1);

namespace Strands\Tools;

use Generator;
use Strands\Messages\ToolResultBlock;

interface Tool
{
    public function name(): string;

    public function description(): string;

    public function spec(): ToolSpec;

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator;
}
