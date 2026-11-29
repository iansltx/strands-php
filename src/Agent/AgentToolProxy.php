<?php

declare(strict_types=1);

namespace Strands\Agent;

use Generator;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\ToolStreamEvent;

final readonly class AgentToolProxy
{
    public function __construct(
        private LocalAgent $agent,
        private bool $recordDirectCalls = false,
        private ?string $toolName = null,
    ) {
    }

    public function __get(string $name): self
    {
        return new self($this->agent, $this->recordDirectCalls, $name);
    }

    /** @param array<int, mixed> $arguments */
    public function __call(string $name, array $arguments): mixed
    {
        $input = $arguments[0] ?? [];
        if (!is_array($input)) {
            throw new \InvalidArgumentException(
                "Direct tool calls expect the first argument to be an input array.",
            );
        }

        return $this->agent->callTool($name, $input, $this->recordDirectCalls);
    }

    public function record(bool $recordDirectCalls = true): self
    {
        return new self($this->agent, $recordDirectCalls, $this->toolName);
    }

    /** @param array<string, mixed> $input */
    public function invoke(array $input = []): mixed
    {
        return $this->agent->callTool(
            $this->requireToolName(),
            $input,
            $this->recordDirectCalls,
        );
    }

    /** @param array<string, mixed> $input */
    public function result(array $input = []): ToolResultBlock
    {
        return $this->agent->callToolResult(
            $this->requireToolName(),
            $input,
            $this->recordDirectCalls,
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock>
     */
    public function stream(array $input = []): Generator
    {
        return yield from $this->agent->streamTool(
            $this->requireToolName(),
            $input,
            $this->recordDirectCalls,
        );
    }

    public function name(): string
    {
        return $this->requireToolName();
    }

    private function requireToolName(): string
    {
        if ($this->toolName === null) {
            throw new \BadMethodCallException(
                "Select a tool before invoking a tool handle.",
            );
        }

        return $this->toolName;
    }
}
