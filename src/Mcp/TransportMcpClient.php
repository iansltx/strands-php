<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Strands\Messages\TextBlock;
use Strands\Types\PaginatedList;

final class TransportMcpClient implements McpClient
{
    private ?McpInitializeResult $initializeResult = null;

    /** @var array<string, string> */
    private array $toolTaskSupport = [];

    private bool $closed = false;

    public function __construct(
        private McpTransport $transport,
        public McpClientConfig $config = new McpClientConfig(),
    ) {
    }

    public function start(): self
    {
        $this->initialize();

        return $this;
    }

    public function initialize(): McpInitializeResult
    {
        if ($this->initializeResult instanceof McpInitializeResult) {
            return $this->initializeResult;
        }

        $this->closed = false;
        $result = McpInitializeResult::fromArray(
            $this->request("initialize", $this->config->initializeParams()),
        );
        $this->initializeResult = $result;

        if ($this->transport instanceof McpNotificationTransport) {
            $this->transport->notify("notifications/initialized");
        }

        $this->dispatchEvent(
            "mcp.client.initialized",
            result: $result->toArray(),
        );

        return $result;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->dispatchEvent("mcp.client.closing");
        if ($this->transport instanceof McpClosableTransport) {
            $this->transport->close();
        }

        $this->initializeResult = null;
        $this->toolTaskSupport = [];
        $this->closed = true;
        $this->dispatchEvent("mcp.client.closed");
    }

    public function isInitialized(): bool
    {
        return $this->initializeResult instanceof McpInitializeResult;
    }

    public function initializeResult(): ?McpInitializeResult
    {
        return $this->initializeResult;
    }

    public function serverInstructions(): ?string
    {
        return $this->initializeResult?->instructions;
    }

    /** @return array<string, mixed> */
    public function serverCapabilities(): array
    {
        return $this->initializeResult === null ? [] : $this->initializeResult->capabilities;
    }

    /** @return array<string, mixed> */
    public function serverInfo(): array
    {
        return $this->initializeResult === null ? [] : $this->initializeResult->serverInfo;
    }

    /** @return list<McpTool> */
    public function listTools(?McpToolFilter $filter = null): array
    {
        $tools = [];
        $paginationToken = null;
        do {
            $page = $this->listToolsPage($paginationToken, $filter);
            foreach ($page->all() as $tool) {
                $tools[] = $tool;
            }

            $paginationToken = $page->paginationToken();
        } while ($paginationToken !== null);

        return $tools;
    }

    /** @return PaginatedList<McpTool> */
    public function listToolsPage(
        ?string $paginationToken = null,
        ?McpToolFilter $filter = null,
    ): PaginatedList {
        $response = $this->request(
            "tools/list",
            $this->paginationParams($paginationToken),
        );
        $toolsData = $response["tools"] ?? [];
        if (!is_array($toolsData)) {
            throw new \UnexpectedValueException(
                "MCP tools/list response must include a tools array.",
            );
        }

        $tools = [];
        $effectiveFilter = $filter ?? $this->config->toolFilter;
        foreach ($toolsData as $toolData) {
            if (!is_array($toolData)) {
                throw new \UnexpectedValueException(
                    "MCP tools/list entries must be arrays.",
                );
            }

            /** @var array<string, mixed> $toolData */
            $tool = McpTool::fromArray($toolData);
            $this->cacheToolTaskSupport($tool);
            if ($effectiveFilter === null || $effectiveFilter->allows($tool)) {
                $tools[] = $tool;
            }
        }

        return new PaginatedList($tools, $this->paginationToken($response));
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $meta
     */
    public function callTool(
        string $name,
        array $arguments,
        ?array $meta = null,
    ): McpToolResult {
        if ($name === "") {
            throw new \InvalidArgumentException(
                "MCP tool name must not be empty.",
            );
        }

        if ($this->shouldUseTask($name)) {
            return $this->callToolAsTask($name, $arguments, $meta);
        }

        try {
            return McpToolResult::fromArray(
                $this->request(
                    "tools/call",
                    $this->toolCallParams($name, $arguments, $meta),
                ),
            );
        } catch (McpProtocolException $exception) {
            if (
                $exception->jsonRpcCode === -32042 &&
                $this->config->elicitationHandler !== null
            ) {
                return $this->handleElicitation($exception);
            }

            throw $exception;
        }
    }

    /** @return PaginatedList<McpPrompt> */
    public function listPrompts(?string $paginationToken = null): PaginatedList
    {
        $response = $this->request(
            "prompts/list",
            $this->paginationParams($paginationToken),
        );
        $promptsData = $response["prompts"] ?? [];
        if (!is_array($promptsData)) {
            throw new \UnexpectedValueException(
                "MCP prompts/list response must include a prompts array.",
            );
        }

        $prompts = [];
        foreach ($promptsData as $promptData) {
            if (!is_array($promptData)) {
                throw new \UnexpectedValueException(
                    "MCP prompts/list entries must be arrays.",
                );
            }

            /** @var array<string, mixed> $promptData */
            $prompts[] = McpPrompt::fromArray($promptData);
        }

        return new PaginatedList($prompts, $this->paginationToken($response));
    }

    /** @param array<string, mixed> $arguments */
    public function getPrompt(
        string $name,
        array $arguments = [],
    ): McpPromptResult {
        if ($name === "") {
            throw new \InvalidArgumentException(
                "MCP prompt name must not be empty.",
            );
        }

        return McpPromptResult::fromArray(
            $this->request("prompts/get", [
                "name" => $name,
                "arguments" => $arguments,
            ]),
        );
    }

    /** @param array<string, mixed> $arguments */
    public function callPrompt(
        string $name,
        array $arguments = [],
    ): McpPromptResult {
        return $this->getPrompt($name, $arguments);
    }

    /** @return PaginatedList<McpResource> */
    public function listResources(
        ?string $paginationToken = null,
    ): PaginatedList {
        $response = $this->request(
            "resources/list",
            $this->paginationParams($paginationToken),
        );
        $resourcesData = $response["resources"] ?? [];
        if (!is_array($resourcesData)) {
            throw new \UnexpectedValueException(
                "MCP resources/list response must include a resources array.",
            );
        }

        $resources = [];
        foreach ($resourcesData as $resourceData) {
            if (!is_array($resourceData)) {
                throw new \UnexpectedValueException(
                    "MCP resources/list entries must be arrays.",
                );
            }

            /** @var array<string, mixed> $resourceData */
            $resources[] = McpResource::fromArray($resourceData);
        }

        return new PaginatedList($resources, $this->paginationToken($response));
    }

    public function readResource(string $uri): McpReadResourceResult
    {
        if ($uri === "") {
            throw new \InvalidArgumentException(
                "MCP resource URI must not be empty.",
            );
        }

        return McpReadResourceResult::fromArray(
            $this->request("resources/read", ["uri" => $uri]),
        );
    }

    /** @return PaginatedList<McpResourceTemplate> */
    public function listResourceTemplates(
        ?string $paginationToken = null,
    ): PaginatedList {
        $response = $this->request(
            "resources/templates/list",
            $this->paginationParams($paginationToken),
        );
        $templatesData = $response["resourceTemplates"] ?? [];
        if (!is_array($templatesData)) {
            throw new \UnexpectedValueException(
                "MCP resources/templates/list response must include a resourceTemplates array.",
            );
        }

        $templates = [];
        foreach ($templatesData as $templateData) {
            if (!is_array($templateData)) {
                throw new \UnexpectedValueException(
                    "MCP resource template entries must be arrays.",
                );
            }

            /** @var array<string, mixed> $templateData */
            $templates[] = McpResourceTemplate::fromArray($templateData);
        }

        return new PaginatedList($templates, $this->paginationToken($response));
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $meta
     */
    public function callToolAsTask(
        string $name,
        array $arguments,
        ?array $meta = null,
    ): McpToolResult {
        $taskConfig = $this->config->taskExecution;
        if ($taskConfig === null) {
            return McpToolResult::text(
                "MCP task execution is not enabled.",
                true,
            );
        }

        $params = [
            "name" => $name,
            "arguments" => $arguments,
            "ttl" => $taskConfig->ttlMilliseconds,
        ];
        if ($meta !== null) {
            $params["_meta"] = $meta;
        }

        $created = $this->request($taskConfig->createMethod, $params);
        $taskId = $this->taskIdFromResponse($created);
        $this->dispatchEvent("mcp.task.created", result: $created);

        $deadline = microtime(true) + $taskConfig->pollTimeoutSeconds;
        do {
            $statusResponse = $this->request($taskConfig->getMethod, [
                "taskId" => $taskId,
            ]);
            $status = $this->taskStatusFromResponse($statusResponse);
            $this->dispatchEvent(
                "mcp.task.status",
                result: ["taskId" => $taskId, "status" => $status],
            );

            if ($status === "completed") {
                $result = $this->taskResult($taskConfig, $taskId);
                $this->dispatchEvent(
                    "mcp.task.completed",
                    result: ["taskId" => $taskId],
                );

                return $result;
            }

            if ($status === "failed") {
                return McpToolResult::text(
                    $this->taskMessageFromResponse(
                        $statusResponse,
                        "Task failed.",
                    ),
                    true,
                );
            }

            if ($status === "cancelled" || $status === "canceled") {
                return McpToolResult::text("Task was cancelled.", true);
            }

            usleep($taskConfig->pollIntervalMilliseconds * 1_000);
        } while (microtime(true) < $deadline);

        return McpToolResult::text(
            sprintf("Task %s polling timed out.", $taskId),
            true,
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = []): array
    {
        if ($this->closed) {
            throw new \RuntimeException(
                "MCP client is closed. Call initialize() before issuing requests.",
            );
        }

        $this->dispatchEvent("mcp.request.started", $method, $params);
        $startedAt = hrtime(true);
        try {
            $result = $this->transport->request($method, $params);
            $durationMs = (hrtime(true) - $startedAt) / 1_000_000;
            $this->dispatchEvent(
                "mcp.request.completed",
                $method,
                $params,
                $result,
                null,
                $durationMs,
            );

            return $result;
        } catch (\Throwable $exception) {
            $durationMs = (hrtime(true) - $startedAt) / 1_000_000;
            $this->dispatchEvent(
                "mcp.request.failed",
                $method,
                $params,
                null,
                $exception,
                $durationMs,
            );

            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed>|null $result
     */
    private function dispatchEvent(
        string $type,
        ?string $method = null,
        array $params = [],
        ?array $result = null,
        ?\Throwable $exception = null,
        ?float $durationMs = null,
    ): void {
        $this->config->hooks?->dispatch(
            new McpClientEvent(
                $type,
                $this->config->serverName,
                $method,
                $params,
                $result,
                $exception,
                $durationMs,
            ),
        );
    }

    /** @return array<string, mixed> */
    private function paginationParams(?string $paginationToken): array
    {
        return $paginationToken === null ? [] : ["cursor" => $paginationToken];
    }

    /** @param array<string, mixed> $response */
    private function paginationToken(array $response): ?string
    {
        $token =
            $response["nextCursor"] ?? ($response["paginationToken"] ?? null);

        return is_string($token) && $token !== "" ? $token : null;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $meta
     * @return array<string, mixed>
     */
    private function toolCallParams(
        string $name,
        array $arguments,
        ?array $meta,
    ): array {
        $params = [
            "name" => $name,
            "arguments" => $arguments,
        ];

        if ($meta !== null) {
            $params["_meta"] = $meta;
        }

        return $params;
    }

    private function cacheToolTaskSupport(McpTool $tool): void
    {
        $taskSupport = $tool->execution["taskSupport"] ?? null;
        if (is_string($taskSupport) && $taskSupport !== "") {
            $this->toolTaskSupport[$tool->name] = $taskSupport;
        }
    }

    private function shouldUseTask(string $name): bool
    {
        if (
            $this->config->taskExecution === null ||
            !$this->hasServerTaskSupport()
        ) {
            return false;
        }

        return in_array(
            $this->toolTaskSupport[$name] ?? null,
            ["required", "optional"],
            true,
        );
    }

    private function hasServerTaskSupport(): bool
    {
        $capabilities = $this->serverCapabilities();
        $tasks =
            $capabilities["tasks"] ??
            ($capabilities["experimental"]["tasks"] ?? null);
        if ($tasks === true) {
            return true;
        }

        if (!is_array($tasks)) {
            return false;
        }

        $requests = $tasks["requests"] ?? null;
        if ($requests === true) {
            return true;
        }

        if (!is_array($requests)) {
            return $tasks !== [];
        }

        $tools = $requests["tools"] ?? null;
        if ($tools === true) {
            return true;
        }

        if (!is_array($tools)) {
            return false;
        }

        return ($tools["call"] ?? false) === true;
    }

    /** @param array<string, mixed> $response */
    private function taskIdFromResponse(array $response): string
    {
        $task = $response["task"] ?? null;
        if (is_array($task)) {
            $taskId = $task["taskId"] ?? ($task["id"] ?? null);
            if (is_string($taskId) && $taskId !== "") {
                return $taskId;
            }
        }

        $taskId = $response["taskId"] ?? ($response["id"] ?? null);
        if (is_string($taskId) && $taskId !== "") {
            return $taskId;
        }

        throw new \UnexpectedValueException(
            "MCP task creation response did not include a task id.",
        );
    }

    /** @param array<string, mixed> $response */
    private function taskStatusFromResponse(array $response): string
    {
        $task = $response["task"] ?? $response;
        if (!is_array($task)) {
            return "unknown";
        }

        $status = $task["status"] ?? null;
        if (is_string($status) && $status !== "") {
            return strtolower($status);
        }

        if (is_array($status)) {
            $state = $status["state"] ?? null;
            if (is_string($state) && $state !== "") {
                return strtolower($state);
            }
        }

        return "unknown";
    }

    /** @param array<string, mixed> $response */
    private function taskMessageFromResponse(
        array $response,
        string $fallback,
    ): string {
        foreach (["statusMessage", "message"] as $key) {
            $value = $response[$key] ?? null;
            if (is_string($value) && $value !== "") {
                return $value;
            }
        }

        $task = $response["task"] ?? null;
        if (is_array($task)) {
            $value = $task["statusMessage"] ?? ($task["message"] ?? null);
            if (is_string($value) && $value !== "") {
                return $value;
            }
        }

        return $fallback;
    }

    private function taskResult(
        McpTaskExecutionConfig $taskConfig,
        string $taskId,
    ): McpToolResult {
        $resultResponse = $this->request($taskConfig->resultMethod, [
            "taskId" => $taskId,
        ]);
        $result = $resultResponse["result"] ?? $resultResponse;
        if (!is_array($result)) {
            return McpToolResult::text(
                "Task completed but result payload was invalid.",
                true,
            );
        }

        /** @var array<string, mixed> $result */
        return McpToolResult::fromArray($result);
    }

    private function handleElicitation(
        McpProtocolException $exception,
    ): McpToolResult {
        $handler = $this->config->elicitationHandler;
        if ($handler === null) {
            throw $exception;
        }

        $responses = [];
        foreach ($this->elicitationRequests($exception) as $request) {
            $responses[] = [
                "request" => $request->toArray(),
                "response" => $handler->handle($request)->toArray(),
            ];
        }

        return new McpToolResult(
            content: [new TextBlock("MCP elicitation handled.")],
            isError: true,
            structuredContent: ["elicitations" => $responses],
            metadata: ["mcpErrorCode" => $exception->jsonRpcCode],
        );
    }

    /** @return list<McpElicitationRequest> */
    private function elicitationRequests(McpProtocolException $exception): array
    {
        $data = $exception->data;
        if (!is_array($data)) {
            return [
                new McpElicitationRequest(message: $exception->getMessage()),
            ];
        }

        $items =
            $data["elicitations"] ?? (array_is_list($data) ? $data : [$data]);
        if (!is_array($items)) {
            return [McpElicitationRequest::fromArray($data)];
        }

        $requests = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $requests[] = McpElicitationRequest::fromArray($item);
            }
        }

        if ($requests === []) {
            $requests[] = new McpElicitationRequest(
                message: $exception->getMessage(),
            );
        }

        return $requests;
    }
}
