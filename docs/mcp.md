# MCP compatibility boundaries

The bounded MCP catch-up targets harness-sdk `823eabffa8a18de92a781697eafb3c221103169e`, using Python's `tools/mcp/_compat.py` and `mcp_client.py` plus TypeScript's `mcp/client.ts` and their tests. It does **not** establish complete support for the current MCP protocol.

## Connection negotiation

`McpClientConfig::useServerDiscovery` now defaults to `true`. An explicit `initialize()` or `start()` probes `server/discover` first. A successful discovery does not send the legacy `notifications/initialized` notification. Existing list/call methods retain their transport-direct behavior; this change does not introduce implicit initialization.

A method-not-found response falls back to `initialize` on the same transport. The existing `-32000` fallback is retained for compatibility. A stdio connection failure during the probe closes the process and pipes before attempting the legacy handshake with a fresh process. There is only one legacy attempt, and its failure propagates. Malformed responses and unrelated protocol errors are not treated as stdio connection failures. Set `useServerDiscovery: false` to bypass the probe for known legacy servers.

## Metadata and cancellation

`McpClientConfig::meta` supplies tool-call `_meta`, including model-driven adapter calls and legacy task calls. A non-null per-call `meta` replaces the default; `[]` explicitly disables it. No active trace context is injected. A configured progress callback still adds its generated `progressToken` to the effective metadata.

`McpToolAdapter::client()` returns the adapter's existing client. The adapter forwards the live `ToolContext::cancellationSignal` through `McpCancellationToken`, observing both pre-call cancellation and cancellation during the synchronous request. Token reset clears only its local flag, not an externally owned signal. Cancellation remains best-effort: synchronous HTTP/stdio requests are not interrupted mid-read.

## Bounded lists and retries

`McpClientConfig::listMaxPages` defaults to **64** and must be non-negative. `0` explicitly disables the cap. If a continuation cursor remains after the allowed pages, aggregation throws rather than silently returning a partial list. Repeated cursors cannot cause an unbounded default loop.

- `listTools($filter)` aggregates pages and keeps its original filter argument.
- `listToolsPage($paginationToken, $filter)` always returns exactly one page, even without a token.
- `listPrompts()`, `listResources()`, and `listResourceTemplates()` now aggregate pages, returning a `PaginatedList` with no continuation token after successful completion.
- Passing a non-null token to those three methods fetches exactly one page and preserves its continuation token. This bypasses the aggregation cap.

`McpConfigLoader` accepts `meta`, `listMaxPages`, `useServerDiscovery`, and `inputRequiredMaxRounds` in server config and retains the corresponding defaults and callback handlers.

Input-required retries keep the existing configurable round cap (default **10** retries after the initial request). A round with no resolved input responses waits **50 ms** before retrying, including state-only polling for tools, prompts, and resources. Rounds that resolve embedded input requests do not add this polling delay.

## Callbacks and tool exposure

Progress callback exceptions are written to PHP's error log and do not fail the tool call. Multiple `notifications/tools/list_changed` notifications in one drain cause one refresh; notifications encountered during that refresh cannot recurse into another refresh.

The provider rejects a prefixed adapter name longer than **64** characters with an actionable error. With `continueOnError: true`, it logs a warning and skips only that tool. Prefix concatenation, remote-name filtering, and the existing PHP tool-name validator are unchanged.

## Deliberately deferred

- SEP-2663's finalized task schema/method/header layer is **not implemented** by this unit. Existing task methods (`tools/call_as_task`, `tasks/get`, `tasks/get_result`) and legacy task tests remain. The pre-existing extension-capability detection must not be taken as finalized protocol support.
- Active trace injection belongs to the upcoming telemetry work.
- The full modern negotiation/header and subscription transport layers remain separate protocol work; probe-first negotiation alone is not full 2026 protocol parity.

Regression tests: `tests/Unit/CurrentMcpConnectionTest.php` and `tests/Unit/CurrentMcpListingTest.php`, using fake transports, Guzzle mock handlers, and deterministic local stdio scripts without network access.
