<?php

declare(strict_types=1);

namespace Strands\Mcp;

/** Finalized SEP-2663 operations, separated from the legacy task wire methods. @internal */
trait McpV2TaskMethods
{
    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $meta
     */
    public function submitTool(
        string $name,
        array $arguments = [],
        ?array $meta = null,
        ?McpTaskRequestOptions $options = null,
    ): McpToolResult|McpCreateTaskResult {
        if ($name === '') {
            throw new \InvalidArgumentException('MCP tool name must not be empty.');
        }
        $this->assertTaskActive($options);
        $taskConfig = $this->taskConfiguration();
        $deadline = $this->taskRuntime->now() + ($options->timeoutMilliseconds ?? $taskConfig->requestTimeoutMilliseconds) / 1_000;
        $this->requireV2Tasks($deadline, $options?->cancellation);
        $meta = $this->effectiveToolMeta($meta);
        $responses = null;
        $state = null;
        for ($round = 0;; $round++) {
            $params = $this->toolCallParams($name, $arguments, $meta);
            if ($responses !== null) {
                $params['inputResponses'] = (object) $responses;
            }
            if ($state !== null) {
                $params['requestState'] = $state;
            }
            $remaining = $this->taskRemaining($deadline);
            $response = $this->v2TaskRequest('tools/call', $params, new McpTaskRequestOptions($remaining, $options?->cancellation));
            if (($response['resultType'] ?? null) === 'task') {
                $handle = new McpCreateTaskResult($response);
                if ($options?->cancellation?->isCancelled() || $this->taskRuntime->now() >= $deadline) {
                    try {
                        $this->cancelTask($handle->taskId, new McpTaskRequestOptions(min(1_000, $taskConfig->requestTimeoutMilliseconds)));
                    } catch (\Throwable) {
                    }
                    $this->assertTaskActive($options);
                    throw new McpTaskTimeoutException('MCP task submit deadline exceeded.');
                }
                return $handle;
            }
            $this->assertTaskActive($options);
            $this->taskRemaining($deadline);
            if (!$this->isInputRequired($response)) {
                return McpTaskPayload::toolResult($response);
            }
            if ($round >= $this->config->inputRequiredMaxRounds) {
                throw new McpInputRequiredRoundsExceededException($this->config->inputRequiredMaxRounds);
            }
            $requests = $response['inputRequests'] ?? ($response['input_requests'] ?? []);
            if (!is_array($requests)) {
                throw new \UnexpectedValueException('Invalid MCP task-aware input requests.');
            }
            $responses = [];
            foreach ($requests as $key => $request) {
                if (!is_array($request)) {
                    throw new \UnexpectedValueException('Invalid MCP task-aware input request.');
                }
                /** @var array<string, mixed> $request */
                $responses[(string) $key] = $this->resolveTaskInput(new McpTaskInputRequest($request), (string) $key)->value;
                $this->assertTaskActive($options);
                $this->taskRemaining($deadline);
            }
            if ($responses === []) {
                $this->taskRuntime->sleep(min(50, $this->taskRemaining($deadline)));
                $responses = null;
            }
            $state = $this->requestState($response);
        }
    }

    public function getTask(string $taskId, ?McpTaskRequestOptions $options = null): McpGetTaskResult
    {
        $this->assertTaskId($taskId);
        $result = new McpGetTaskResult($this->v2TaskRequest('tasks/get', ['taskId' => $taskId], $options));
        if ($result->taskId !== $taskId) {
            throw new \UnexpectedValueException('MCP tasks/get response returned a different taskId.');
        }
        return $result;
    }

    /** @param array<string, McpTaskInputResponse> $inputResponses */
    public function updateTask(string $taskId, array $inputResponses, ?McpTaskRequestOptions $options = null): McpUpdateTaskResult
    {
        $this->assertTaskId($taskId);
        $responses = [];
        foreach ($inputResponses as $key => $response) {
            if (!$response instanceof McpTaskInputResponse) {
                throw new \InvalidArgumentException('MCP tasks/update requires typed input responses.');
            }
            $responses[$key] = $response->value;
        }
        return new McpUpdateTaskResult($this->v2TaskRequest('tasks/update', ['taskId' => $taskId, 'inputResponses' => (object) $responses], $options));
    }

    public function cancelTask(string $taskId, ?McpTaskRequestOptions $options = null): McpCancelTaskResult
    {
        $this->assertTaskId($taskId);
        return new McpCancelTaskResult($this->v2TaskRequest('tasks/cancel', ['taskId' => $taskId], $options));
    }

    /** @internal */
    public function resolveTaskInput(McpTaskInputRequest $request, string $key, ?string $taskId = null): McpTaskInputResponse
    {
        if ($this->config->taskInputHandler !== null) {
            return $this->config->taskInputHandler->handle($request, $key);
        }
        if ($request->method !== 'elicitation/create' || $this->config->elicitationHandler === null) {
            throw new McpProtocolException(-32601, 'No MCP input handler is registered for ' . $request->method);
        }
        $params = $request->params;
        if (($params['mode'] ?? null) === 'url' && !isset($params['elicitationId'])) {
            $params['elicitationId'] = $taskId === null ? $key : 'task:' . $taskId . ':' . $key;
        }
        return new McpTaskInputResponse($this->config->elicitationHandler->handle(McpElicitationRequest::fromArray($params))->toArray());
    }

    private function supportsV2Tasks(): bool
    {
        return $this->config->taskExecution !== null && !$this->legacySession &&
            $this->initializeResult?->protocolVersion === '2026-07-28' &&
            $this->advertisesTasksExtension($this->serverCapabilities());
    }

    private function taskConfiguration(): McpTaskExecutionConfig
    {
        return $this->config->taskExecution ?? throw new \RuntimeException('SEP-2663 task operations require taskExecution configuration.');
    }

    private function requireV2Tasks(float $deadline, ?McpCancellationToken $cancellation): McpTaskExecutionConfig
    {
        $config = $this->taskConfiguration();
        $this->initializeSession($deadline, $cancellation);
        $this->assertTaskActive(new McpTaskRequestOptions(cancellation: $cancellation));
        $this->taskRemaining($deadline);
        if (!$this->supportsV2Tasks()) {
            throw new \RuntimeException('SEP-2663 task operations require negotiated MCP protocol 2026-07-28 and the ' . self::TASKS_EXTENSION . ' extension.');
        }
        return $config;
    }

    /** @return array<string, mixed> */
    private function taskMetadata(): array
    {
        $capabilities = $this->config->initializeParams()['capabilities'];
        $extensions = $capabilities['extensions'] ?? [];
        $extensions[self::TASKS_EXTENSION] = (object) [];
        $capabilities['extensions'] = $extensions;
        return [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientInfo' => $this->config->clientInfo,
            'io.modelcontextprotocol/clientCapabilities' => $capabilities,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function v2TaskRequest(string $method, array $params, ?McpTaskRequestOptions $options): array
    {
        $this->assertTaskActive($options);
        $taskConfig = $this->taskConfiguration();
        $timeout = $options->timeoutMilliseconds ?? $taskConfig->requestTimeoutMilliseconds;
        $deadline = $this->taskRuntime->now() + $timeout / 1_000;
        $this->requireV2Tasks($deadline, $options?->cancellation);
        $headers = ['Mcp-Method' => $method];
        $name = $params[$method === 'tools/call' ? 'name' : 'taskId'];
        $headers['Mcp-Name'] = McpTaskHeaders::encode($name);
        if ($method === 'tools/call') {
            $headers = array_replace($headers, McpTaskHeaders::parameters($this->toolDefinitions[$name]->inputSchema ?? null, $params['arguments']));
        }
        $timeout = $this->taskRemaining($deadline);
        try {
            $result = $this->request($method, $params, new McpRequestOptions($timeout, $headers));
        } catch (\Throwable $exception) {
            if ($this->taskRuntime->now() >= $deadline) {
                throw new McpTaskTimeoutException('MCP task request deadline exceeded.', previous: $exception);
            }
            throw $exception;
        }
        if ($method !== 'tools/call') {
            $this->assertTaskActive($options);
            $this->taskRemaining($deadline);
        }
        return $result;
    }

    private function assertTaskId(string $taskId): void
    {
        if ($taskId === '') {
            throw new \InvalidArgumentException('MCP taskId must not be empty.');
        }
    }

    private function assertTaskActive(?McpTaskRequestOptions $options): void
    {
        if ($options?->cancellation?->isCancelled()) {
            throw new McpTaskCancelledException(self::CANCELLED_MESSAGE);
        }
    }

    private function taskRemaining(float $deadline): int
    {
        $remaining = (int) ceil(($deadline - $this->taskRuntime->now()) * 1_000);
        if ($remaining <= 0) {
            throw new McpTaskTimeoutException('MCP task request deadline exceeded.');
        }
        return $remaining;
    }
}
