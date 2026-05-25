<?php

declare(strict_types=1);

namespace Strands\Experimental\Steering\Handlers\Llm;

use Strands\Experimental\Steering\Core\SteeringAction;
use Strands\Experimental\Steering\Core\SteeringContext;
use Strands\Experimental\Steering\Core\SteeringHandler;

final readonly class LlmHandler implements SteeringHandler
{
    /** @param callable(SteeringContext): list<SteeringAction>|SteeringAction|null $resolver */
    public function __construct(private mixed $resolver)
    {
        if (!is_callable($this->resolver)) {
            throw new \InvalidArgumentException('LLM steering resolver must be callable.');
        }
    }

    /** @return list<SteeringAction> */
    public function handle(SteeringContext $context): array
    {
        $result = ($this->resolver)($context);
        if ($result === null) {
            return [];
        }

        if ($result instanceof SteeringAction) {
            return [$result];
        }

        if (!is_array($result)) {
            throw new \UnexpectedValueException('LLM steering resolver must return actions, one action, or null.');
        }

        foreach ($result as $action) {
            if (!$action instanceof SteeringAction) {
                throw new \UnexpectedValueException('LLM steering resolver arrays must contain SteeringAction instances.');
            }
        }

        return array_values($result);
    }
}
