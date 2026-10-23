<?php

declare(strict_types=1);

namespace Strands\Mcp;

/** Optional finalized task lifecycle API; existing McpClient implementations remain source-compatible. */
interface McpTaskClient extends McpClient
{
    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $meta
     */
    public function submitTool(string $name, array $arguments = [], ?array $meta = null, ?McpTaskRequestOptions $options = null): McpToolResult|McpCreateTaskResult;

    public function getTask(string $taskId, ?McpTaskRequestOptions $options = null): McpGetTaskResult;

    /** @param array<string, McpTaskInputResponse> $inputResponses */
    public function updateTask(string $taskId, array $inputResponses, ?McpTaskRequestOptions $options = null): McpUpdateTaskResult;

    public function cancelTask(string $taskId, ?McpTaskRequestOptions $options = null): McpCancelTaskResult;
}
