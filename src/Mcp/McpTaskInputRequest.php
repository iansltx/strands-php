<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpTaskInputRequest
{
    public string $method;
    /** @var array<string, mixed> */
    public array $params;

    /** @param array<string, mixed> $value */
    public function __construct(array $value)
    {
        $method = $value['method'] ?? null;
        $params = $value['params'] ?? [];
        if (!is_array($params) || !in_array($method, ['elicitation/create', 'sampling/createMessage', 'roots/list'], true)) {
            throw new \UnexpectedValueException('Invalid MCP task input request.');
        }
        if ($method === 'elicitation/create') {
            $mode = $params['mode'] ?? 'form';
            if (
                !is_string($params['message'] ?? null) ||
                !in_array($mode, ['form', 'url'], true) ||
                ($mode === 'form' && (!is_array($params['requestedSchema'] ?? null) || ($params['requestedSchema']['type'] ?? null) !== 'object')) ||
                ($mode === 'url' && !is_string($params['url'] ?? null))
            ) {
                throw new \UnexpectedValueException('Invalid MCP task elicitation request.');
            }
        }
        if ($method === 'sampling/createMessage') {
            if (!is_array($params['messages'] ?? null) || !array_is_list($params['messages']) || !is_int($params['maxTokens'] ?? null)) {
                throw new \UnexpectedValueException('Invalid MCP task sampling request.');
            }
            foreach ($params['messages'] as $message) {
                if (!is_array($message) || !in_array($message['role'] ?? null, ['user', 'assistant'], true) || !is_array($message['content'] ?? null)) {
                    throw new \UnexpectedValueException('Invalid MCP task sampling message.');
                }
                McpTaskPayload::validateContent(array_is_list($message['content']) ? $message['content'] : [$message['content']]);
            }
        }
        $this->method = $method;
        /** @var array<string, mixed> $params */
        $this->params = $params;
    }
}
