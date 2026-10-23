<?php

declare(strict_types=1);

namespace Strands\Mcp;

/** Synchronous task orchestration; cancellation is observed only between blocking operations. @internal */
final readonly class McpTaskRunner
{
    public function __construct(private TransportMcpClient $client, private McpTaskRuntime $runtime)
    {
    }

    /** @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $meta
     */
    public function call(string $name, array $arguments, ?array $meta, ?McpCancellationToken $cancellation, ?float $deadline = null): McpToolResult
    {
        $config = $this->client->config->taskExecution ?? throw new \LogicException('Tasks are not enabled.');
        $deadline ??= $this->runtime->now() + $config->pollTimeoutSeconds;
        $task = null;
        $settled = false;
        try {
            // Do not discard a handle if the caller cancels while the synchronous
            // create request is in flight. Record it before checking cancellation.
            $this->check($deadline, $cancellation);
            $result = $this->client->submitTool($name, $arguments, $meta, $this->options($deadline, $config));
            if ($result instanceof McpCreateTaskResult) {
                $task = $result;
            }
            $this->check($deadline, $cancellation);
            if ($result instanceof McpToolResult) {
                $settled = true;
                return $result;
            }
            $current = $result;
            $answered = [];
            $stale = false;
            while (true) {
                $this->check($deadline, $cancellation);
                if ($current instanceof McpGetTaskResult) {
                    if ($current->status === McpTaskStatus::Completed) {
                        $settled = true;
                        return $current->result ?? throw new \LogicException('Missing completed task result.');
                    }
                    if ($current->status === McpTaskStatus::Failed) {
                        $settled = true;
                        $message = $current->error->message ?? 'Task failed';
                        if ($current->statusMessage !== null && $current->statusMessage !== '') {
                            $message .= ': ' . $current->statusMessage;
                        }
                        return McpToolResult::text($message, true);
                    }
                    if ($current->status === McpTaskStatus::Cancelled) {
                        $settled = true;
                        return McpToolResult::text($current->statusMessage ?: 'Task was cancelled', true);
                    }
                    foreach ($current->inputRequests as $key => $request) {
                        if (isset($answered[$key])) {
                            continue;
                        }
                        $this->check($deadline, $cancellation);
                        $response = $this->client->resolveTaskInput($request, (string) $key, $current->taskId);
                        $this->check($deadline, $cancellation);
                        $this->client->updateTask($current->taskId, [$key => $response], $this->options($deadline, $config));
                        $this->check($deadline, $cancellation);
                        $answered[$key] = true;
                    }
                }
                if ($stale || $current->status === McpTaskStatus::Working || $current instanceof McpGetTaskResult) {
                    $interval = max(10, $current->pollIntervalMs ?? $config->pollIntervalMilliseconds);
                    $wake = min($deadline, $this->runtime->now() + $interval / 1_000);
                    while ($this->runtime->now() < $wake) {
                        $this->check($deadline, $cancellation);
                        $this->runtime->sleep(max(1, min(50, (int) ceil(($wake - $this->runtime->now()) * 1_000))));
                    }
                }
                $this->check($deadline, $cancellation);
                $next = $this->client->getTask($task->taskId, $this->options($deadline, $config));
                $this->check($deadline, $cancellation);
                if (McpTask::timestamp($next->createdAt) != McpTask::timestamp($current->createdAt)) {
                    throw new \UnexpectedValueException('MCP task response changed createdAt.');
                }
                $stale = McpTask::timestamp($next->lastUpdatedAt) < McpTask::timestamp($current->lastUpdatedAt);
                if (!$stale) {
                    $current = $next;
                }
            }
        } catch (McpTaskCancelledException) {
            return McpToolResult::text(TransportMcpClient::CANCELLED_MESSAGE, true);
        } catch (\Throwable $exception) {
            if ($this->runtime->now() < $deadline) {
                throw $exception;
            }
            return McpToolResult::text(sprintf('Task %s timed out after %d seconds', $task->taskId ?? '<pending>', $config->pollTimeoutSeconds), true);
        } finally {
            if ($task !== null && !$settled) {
                try {
                    $this->client->cancelTask($task->taskId, new McpTaskRequestOptions(min(1_000, $config->requestTimeoutMilliseconds)));
                } catch (\Throwable) {
                    // Preserve the original error; remote cancellation is cooperative.
                }
            }
        }
    }

    private function options(float $deadline, McpTaskExecutionConfig $config): McpTaskRequestOptions
    {
        return new McpTaskRequestOptions(max(1, min($config->requestTimeoutMilliseconds, (int) ceil(($deadline - $this->runtime->now()) * 1_000))));
    }

    private function check(float $deadline, ?McpCancellationToken $cancellation): void
    {
        if ($cancellation?->isCancelled()) {
            throw new McpTaskCancelledException(TransportMcpClient::CANCELLED_MESSAGE);
        }
        if ($this->runtime->now() >= $deadline) {
            throw new McpTaskTimeoutException('MCP task poll deadline exceeded.');
        }
    }
}
