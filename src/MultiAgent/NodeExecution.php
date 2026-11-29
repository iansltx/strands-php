<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\AgentResult;

/** @internal Terminal result of a node stream. */
final readonly class NodeExecution
{
    public function __construct(
        public AgentResult|MultiAgentRunResult|null $result,
        public float $seconds,
        public bool $timedOut,
        public ?\Throwable $error = null,
    ) {
    }
}
