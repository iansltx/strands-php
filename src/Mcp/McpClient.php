<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Strands\Types\PaginatedList;

interface McpClient
{
    public function initialize(): McpInitializeResult;

    public function close(): void;

    public function isInitialized(): bool;

    /** @return list<McpTool> */
    public function listTools(?McpToolFilter $filter = null): array;

    /** @return PaginatedList<McpTool> */
    public function listToolsPage(
        ?string $paginationToken = null,
        ?McpToolFilter $filter = null,
    ): PaginatedList;

    /**
         * @param array<string, mixed> $arguments
         * @param array<string, mixed>|null $meta
     */
    public function callTool(
        string $name,
        array $arguments,
        ?array $meta = null,
        ?McpCancellationToken $cancellation = null,
        ?McpProgressHandler $progress = null,
    ): McpToolResult;

    /** @return PaginatedList<McpPrompt> */
    public function listPrompts(?string $paginationToken = null): PaginatedList;

    /** @param array<string, mixed> $arguments */
    public function getPrompt(
        string $name,
        array $arguments = [],
    ): McpPromptResult;

    /** @param array<string, mixed> $arguments */
    public function callPrompt(
        string $name,
        array $arguments = [],
    ): McpPromptResult;

    /** @return PaginatedList<McpResource> */
    public function listResources(
        ?string $paginationToken = null,
    ): PaginatedList;

    public function readResource(string $uri): McpReadResourceResult;

    /** @return PaginatedList<McpResourceTemplate> */
    public function listResourceTemplates(
        ?string $paginationToken = null,
    ): PaginatedList;
}
