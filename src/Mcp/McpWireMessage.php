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

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    public static function legacyReply(array $message, ?McpElicitationHandler $handler): array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $reply = ['jsonrpc' => '2.0', 'id' => is_string($id) || is_int($id) ? $id : null];
        if ($reply['id'] === null || !is_string($method)) {
            return $reply + ['error' => ['code' => -32600, 'message' => 'Invalid MCP server request.']];
        }
        if ($method === 'ping') {
            return $reply + ['result' => new \stdClass()];
        }
        if ($method !== 'elicitation/create' || $handler === null) {
            return $reply + ['error' => ['code' => -32601, 'message' => 'Method not found: ' . $method]];
        }

        $params = $message['params'] ?? null;
        if (!is_array($params) || !is_string($params['message'] ?? null) || $params['message'] === '') {
            return $reply + ['error' => ['code' => -32602, 'message' => 'Elicitation requires a message.']];
        }
        $mode = $params['mode'] ?? 'form';
        $request = McpElicitationRequest::fromArray($params);
        if (
            ($mode === 'form' && $request->requestedSchema() === null)
            || ($mode === 'url' && ($request->url === '' || $request->elicitationId === ''))
            || ($mode !== 'form' && $mode !== 'url')
        ) {
            return $reply + ['error' => ['code' => -32602, 'message' => 'Invalid elicitation parameters.']];
        }

        try {
            $result = $handler->handle($request)->toArray();
            if (isset($result['content'])) {
                $result['content'] = (object) $result['content'];
            }
            return $reply + ['result' => $result];
        } catch (McpProtocolException $error) {
            $failure = ['code' => $error->jsonRpcCode, 'message' => $error->getMessage()];
            if ($error->data !== null) {
                $failure['data'] = $error->data;
            }
            return $reply + ['error' => $failure];
        } catch (\Throwable) {
            return $reply + ['error' => ['code' => -32603, 'message' => 'The elicitation handler failed.']];
        }
    }
}
