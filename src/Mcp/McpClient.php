<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Strands\Types\PaginatedList;

interface McpClient
{
    public function initialize(): McpInitializeResult;

    public function close(): void;

    public function isInitialized(): bool;

    /**
     * Aggregate tool pages, bounded by McpClientConfig::listMaxPages.
     *
     * @return list<McpTool>
     */
    public function listTools(?McpToolFilter $filter = null): array;

    /**
     * Fetch exactly one page, even when no token is supplied.
     *
     * @return PaginatedList<McpTool>
     */
    public function listToolsPage(
        ?string $paginationToken = null,
        ?McpToolFilter $filter = null,
    ): PaginatedList;

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $meta Replaces client metadata when non-null; [] disables it.
     */
    public function callTool(
        string $name,
        array $arguments,
        ?array $meta = null,
        ?McpCancellationToken $cancellation = null,
        ?McpProgressHandler $progress = null,
    ): McpToolResult;

    /**
     * Aggregate bounded pages without a token; an explicit token fetches one page.
     *
     * @return PaginatedList<McpPrompt>
     */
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

    /**
     * Aggregate bounded pages without a token; an explicit token fetches one page.
     *
     * @return PaginatedList<McpResource>
     */
    public function listResources(
        ?string $paginationToken = null,
    ): PaginatedList;

    public function readResource(string $uri): McpReadResourceResult;

    /**
     * Aggregate bounded pages without a token; an explicit token fetches one page.
     *
     * @return PaginatedList<McpResourceTemplate>
     */
    public function listResourceTemplates(
        ?string $paginationToken = null,
    ): PaginatedList;
}
