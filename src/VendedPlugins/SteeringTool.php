<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Generator;
use Strands\Agent\Agent;
use Strands\Interrupt\InterruptException;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;

final readonly class SteeringTool implements Tool
{
    public function __construct(
        private Tool $inner,
        private SteeringHandler $handler,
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
        if (!$context->agent instanceof Agent) {
            return new ToolResultBlock(
                $context->toolUse->toolUseId,
                'error',
                [new TextBlock('This steering policy requires a request-response agent.')],
            );
        }
        $action = $this->handler->beforeToolAction(
            $context->agent,
            $context->toolUse,
        );

        if ($action->isGuide()) {
            return $this->guidedResult($context, $action);
        }

        if ($action->isInterrupt()) {
            $interrupt = $this->handler->interruptForTool(
                $context->toolUse,
                $action,
            );
            $approval = $this->handler->approvalFor(
                $context->agent,
                $interrupt,
            );

            if ($approval === null) {
                throw new InterruptException($interrupt);
            }

            if (!$approval) {
                return new ToolResultBlock(
                    toolUseId: $context->toolUse->toolUseId,
                    status: 'error',
                    content: [
                        new TextBlock(
                            'Manual approval denied: ' . $action->reason,
                        ),
                    ],
                );
            }
        }

        $generator = $this->inner->stream($context);
        foreach ($generator as $event) {
            yield $event;
        }

        return $generator->getReturn();
    }

    private function guidedResult(
        ToolContext $context,
        SteeringAction $action,
    ): ToolResultBlock {
        return new ToolResultBlock(
            toolUseId: $context->toolUse->toolUseId,
            status: 'error',
            content: [
                new TextBlock(
                    sprintf(
                        'Tool call cancelled. %s You MUST follow this guidance immediately.',
                        $action->reason,
                    ),
                ),
            ],
        );
    }
}
