<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Generator;
use Strands\Messages\ToolResultBlock;
use Strands\Models\Model;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;

final readonly class ContextOffloadingTool implements Tool
{
    public function __construct(
        private Tool $inner,
        private ContextOffloader $offloader,
    ) {
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function description(): string
    {
        return $this->inner->description();
    }

    public function spec(): ToolSpec
    {
        return $this->inner->spec();
    }

    /** @return Generator<int, \Strands\Tools\ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        $generator = $this->inner->stream($context);
        foreach ($generator as $event) {
            yield $event;
        }

        $result = $generator->getReturn();
        $model = $context->agent->model();
        $model = $model instanceof Model ? $model : $context->agent->auxModel();

        return $model === null ? $result : $this->offloader->maybeOffload($result, $model, $this->inner->name());
    }
}
