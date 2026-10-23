<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpCreateTaskResult extends McpTask
{
    /** @param array<string, mixed> $value */
    public function __construct(array $value)
    {
        if (($value['resultType'] ?? null) !== 'task') {
            throw new \UnexpectedValueException('MCP create task result requires resultType task.');
        }
        parent::__construct($value);
    }
}
