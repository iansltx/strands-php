<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Strands\Agent\AgentResult;

/** @internal Terminal result of one concurrent graph node stream. */
final readonly class GraphNodeExecution
{
    public function __construct(
        public AgentResult|MultiAgentRunResult|null $result,
        public float $seconds,
        public bool $timedOut,
        public ?\Throwable $error = null,
    ) {
    }
}
