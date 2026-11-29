# Model Context Protocol

The SDK can attach MCP tools to an Agent or a harness. Load a JSON config file or an array with `McpConfigLoader::load()`. A harness can take the same config through `mcpServers`. Servers appear in config order, and their tool order is preserved unless the agent explicitly sorts tool specs.

```php
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Mcp\McpConfigLoader;

$clients = McpConfigLoader::load([
    'mcpServers' => [
        'tools' => [
            'transport' => 'http',
            'url' => 'http://127.0.0.1:8000/mcp',
        ],
    ],
]);
$agent = new Agent(new AgentConfig($model, tools: array_values($clients)));
```

Use `command` with optional `args`, `env`, and `cwd` for a stdio server. For remote servers, configure HTTP headers or OAuth client credentials. `transport: sse` selects the older HTTP/SSE transport. `disabled` skips a server and `continueOnError` permits startup to continue when an optional server is unavailable. [MCP transport specification](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports)

## Connections and tool updates

MCP connections probe `server/discover` by default and fall back to `initialize` for legacy servers. Set `useServerDiscovery: false` when a legacy server is known in advance. Concurrent startup callers share the same handshake. A modern connection sends protocol and capability metadata and uses the routing headers defined by the negotiated protocol. [MCP 2026-07-28 specification](https://modelcontextprotocol.io/specification/2026-07-28)

Tools refresh after list-change notifications. The client supports both subscriptions and legacy notifications. Refreshing one client's tools preserves tools registered by other sources. Set `autoReconnect: true` to recover a dropped HTTP session and rebuild the tool list. Stdio connections can be restarted explicitly.

## Requests and tasks

- `listMaxPages` defaults to 64. Set it to 0 to disable the cap. The page methods follow or return the server's continuation token.
- `McpClientConfig::meta` provides default tool-call metadata. Per-call metadata takes precedence, and active trace context propagates when available. `resetTimeoutOnProgress` can extend the idle window, while `maxTotalRequestSeconds` bounds the call independently.
- A tool can receive a `McpCancellationToken`. The built-in transports observe cancellation while requests and streams are active. Custom transports implement their own interruption and deadline behavior. Remote cancellation is best effort.
- Elicitation handlers can answer a server's legacy in-flight request or the embedded input in modern input-required results. `inputRequiredMaxRounds` bounds retry rounds and defaults to 10.
- Pass `McpTaskExecutionConfig` to enable task routing. When both sides advertise the finalized tasks extension, the client handles task updates, input requests, status, cancellation, and result delivery. Legacy task methods remain available for older servers. Polling yields to other cooperative tasks.

The compatibility tests use deterministic stdio scripts, mock HTTP responses, and loopback endpoints for SSE, Streamable HTTP, and tool subscriptions. [Upstream compatibility audit](upstream-audit/current-head.md)
