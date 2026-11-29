<?php

declare(strict_types=1);

namespace Strands\BackgroundTasks;

use Strands\Messages\ToolUseBlock;

/** @internal */
final readonly class TaskRouting
{
    public function __construct(
        public ToolUseBlock $toolUse,
        public bool $background = false,
        public ?string $error = null,
    ) {
    }
}
