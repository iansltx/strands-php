<?php

declare(strict_types=1);

namespace Strands\Mcp;

/** @internal Keeps the MCP parameter maps object-shaped on the wire. */
final class McpWireMessage
{
    /** @param array<string, mixed> $params */
    public static function parameters(string $method, array $params): \stdClass
    {
        $maps = match ($method) {
            'initialize' => ['_meta', 'capabilities'],
            'tools/call', 'tools/call_as_task', 'prompts/get' => ['_meta', 'arguments', 'inputResponses'],
            default => ['_meta', 'inputResponses'],
        };
        foreach ($maps as $name) {
            if (is_array($params[$name] ?? null)) {
                $params[$name] = (object) $params[$name];
            }
        }

        return (object) $params;
    }
}
