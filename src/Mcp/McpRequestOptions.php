<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpRequestOptions
{
    /**
     * @param array<string, string> $headers
     * @param (\Closure(array<string, mixed>): void)|null $onProgress
     * @param McpToolListSubscription|null $toolListSubscription Internal route for a long-lived tool change subscription.
     */
    public function __construct(
        public int $timeoutMilliseconds,
        public array $headers = [],
        public bool $resetTimeoutOnProgress = false,
        public ?int $maxTotalTimeoutMilliseconds = null,
        public ?McpCancellationToken $cancellation = null,
        public ?\Closure $onProgress = null,
        public ?McpToolListSubscription $toolListSubscription = null,
    ) {
        if ($timeoutMilliseconds < 1) {
            throw new \InvalidArgumentException('MCP request timeout must be positive.');
        }
        if ($maxTotalTimeoutMilliseconds !== null && $maxTotalTimeoutMilliseconds < 1) {
            throw new \InvalidArgumentException('MCP total request timeout must be positive.');
        }
    }
}
