<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpGetTaskResult extends McpTask
{
    /** @var array<string, McpTaskInputRequest> */
    public array $inputRequests;
    public ?McpToolResult $result;
    public ?McpTaskError $error;

    /** @param array<string, mixed> $value */
    public function __construct(array $value)
    {
        if (($value['resultType'] ?? null) !== 'complete') {
            throw new \UnexpectedValueException('MCP get task result requires resultType complete.');
        }
        parent::__construct($value);
        $allowed = match ($this->status) {
            McpTaskStatus::InputRequired => 'inputRequests',
            McpTaskStatus::Completed => 'result',
            McpTaskStatus::Failed => 'error',
            default => null,
        };
        foreach (['inputRequests', 'result', 'error'] as $key) {
            if ($key !== $allowed && array_key_exists($key, $value)) {
                throw new \UnexpectedValueException('MCP task status contains an unexpected status-specific payload.');
            }
        }
        if ($allowed !== null && !is_array($value[$allowed] ?? null)) {
            throw new \UnexpectedValueException('MCP task status requires its status-specific payload.');
        }
        $requests = [];
        if ($this->status === McpTaskStatus::InputRequired) {
            foreach ($value['inputRequests'] as $key => $request) {
                if (!is_array($request)) {
                    throw new \UnexpectedValueException('Invalid MCP task input request.');
                }
                /** @var array<string, mixed> $request */
                $requests[(string) $key] = new McpTaskInputRequest($request);
            }
        }
        $this->inputRequests = $requests;
        $this->result = $this->status === McpTaskStatus::Completed ? McpTaskPayload::toolResult($value['result']) : null;
        $this->error = $this->status === McpTaskStatus::Failed ? new McpTaskError($value['error']) : null;
    }
}
