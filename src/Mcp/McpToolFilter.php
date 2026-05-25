<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpToolFilter
{
    /**
     * @param list<string|callable(McpTool): bool> $allowed
     * @param list<string|callable(McpTool): bool> $rejected
     */
    public function __construct(
        public array $allowed = [],
        public array $rejected = [],
    ) {
        $this->assertMatchers($allowed);
        $this->assertMatchers($rejected);
    }

    /** @param list<string|callable(McpTool): bool> $allowed */
    public static function allow(array $allowed): self
    {
        return new self(allowed: $allowed);
    }

    /** @param list<string|callable(McpTool): bool> $rejected */
    public static function reject(array $rejected): self
    {
        return new self(rejected: $rejected);
    }

    public function allows(McpTool $tool): bool
    {
        if ($this->allowed !== [] && !$this->matches($tool, $this->allowed)) {
            return false;
        }

        if ($this->rejected !== [] && $this->matches($tool, $this->rejected)) {
            return false;
        }

        return true;
    }

    /** @param list<string|callable(McpTool): bool> $patterns */
    private function matches(McpTool $tool, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (is_callable($pattern)) {
                if ((bool) $pattern($tool)) {
                    return true;
                }

                continue;
            }

            if ($this->stringPatternMatches($tool->name, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function stringPatternMatches(string $toolName, string $pattern): bool
    {
        if ($pattern === $toolName) {
            return true;
        }

        if (strlen($pattern) > 2 && $pattern[0] === '/' && str_ends_with($pattern, '/')) {
            return preg_match($pattern, $toolName) === 1;
        }

        if (str_contains($pattern, '*')) {
            $regex = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/';

            return preg_match($regex, $toolName) === 1;
        }

        return false;
    }

    /** @param array<int, mixed> $patterns */
    private function assertMatchers(array $patterns): void
    {
        foreach ($patterns as $pattern) {
            if (!is_string($pattern) && !is_callable($pattern)) {
                throw new \InvalidArgumentException('MCP tool filters must be strings or callables.');
            }
        }
    }
}
