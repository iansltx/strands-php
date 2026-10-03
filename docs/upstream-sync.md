# Strands SDK upstream catch up

This checklist tracks the PHP SDK catch-up from its May 2026 implementation to the upstream SDK releases available on 3 October 2026. Each implementation unit needs deterministic PHPUnit coverage, code style validation, PHPStan validation, and a separate commit. Push only after the implementation and final audit are complete.

Work stopped on 3 October 2026 so the catch-up can move to another session. Read [CATCH_UP_PROGRESS.md](../CATCH_UP_PROGRESS.md) for the takeover instructions, remaining gaps, and preserved source audits/drafts. The catch-up remains incomplete and nothing has been pushed. The next unit is the context manager framework.

## Sources and history

- PHP starting commit: `b91d286` (29 May 2026); behavior originated in `d775eda` (25 May 2026).
- Python comparison baseline: `python/v1.41.0`, `64a6862b8c3053368544a78d4c1c6c31d560d258` (21 May 2026).
- TypeScript comparison baseline: `typescript/v1.3.0`, `61db42875eaa44f9c91790b030f0813e62af5010`.
- Python target: [`python/v1.57.2`](https://github.com/strands-agents/harness-sdk/releases/tag/python%2Fv1.57.2), `c73253db35f6ec1507f8c625b4341ab985de75d2` (1 October 2026).
- TypeScript target: [`typescript/v1.19.0`](https://github.com/strands-agents/harness-sdk/releases/tag/typescript%2Fv1.19.0), `91a44787aa6011a2fe45f8383304504a8099c7e9`.
- Original Python repository: `strands-agents/sdk-python`; original TypeScript repository: `strands-agents/sdk-typescript`.
- Python directory preparation: `babc25c4` (26 May); TypeScript history import: `ea31f486` / `edcaf292` (28 May); subsequent syncs: `5e7ba421` (29 May) and `fe8468e3` (2 June). The resulting repository is [`strands-agents/harness-sdk`](https://github.com/strands-agents/harness-sdk); SDK sources are under `strands-py/` and `strands-ts/`.
- [Migration announcement](https://github.com/strands-agents/harness-sdk/issues/2286). Compare the preserved histories and package paths, including changes before the directory move; ignore docs, CI, harness and CLI-only changes unless they alter SDK behavior.

Python and TypeScript have different release schedules. Python's target tree contains later TypeScript source changes; audit TypeScript against its own published release and identify any deliberate forward ports separately. Language-specific adapters and runtime integrations need a PHP equivalent or an explicit applicability decision, rather than a superficial stub.

## Work checklist

- [x] Identify baselines, current releases and monorepo lineage.
- [x] Restore locked development dependencies (installed PHPUnit 12 differed from locked PHPUnit 13).
- [x] Make Composer quality commands portable across macOS and Linux.
- [ ] Complete release and source audit with a disposition for each SDK behavior change.
- [x] Message tracking identifiers, audio blocks and usage normalization.
- [ ] Provider error handling, request and stream formatting, reasoning signatures and multimodal content.
- [ ] Prompt cache configuration, session routing and cache accounting across providers.
- [ ] Model context limits, utilization and routing strategies; new applicable HTTP providers.
- [ ] Batch tool hooks, execution duration and plugin lifecycle.
- [ ] Invocation limits, cancellation, continuation inputs and agent delegation.
- [ ] Conversation pinning, compression, context strategy presets, stash and retrieval.
- [ ] MCP metadata, loader defaults, lifecycle, authentication and schema recursion bounds.
- [ ] Telemetry semantic attributes, content redaction, spans and retry policy updates.
- [ ] Unified storage and search with memory, filesystem and S3 implementations.
- [ ] Snapshot session management, immutable history, guardrail redaction and safe filesystem persistence.
- [ ] Multi-agent invocation state, accounting, resume behavior, result formatting and plugins.
- [ ] A2A context isolation, agent card URLs, interrupt round trips and status message fallback.
- [ ] Durable checkpoint integration.
- [ ] Bidirectional streaming production namespace, content and event contracts, cancellation, snapshots, storage and restart behavior.
- [ ] Sandbox interfaces and implementations; sandbox-aware vended tools.
- [ ] Interventions, human handoff and middleware equivalents.
- [ ] Memory stores, extraction, injection and persistence.
- [ ] Background task interfaces, task management and delivery.
- [ ] Applicable vended plugins and tools (goal, context injection, sleep, shell, web fetch, MCP router, A2A client).
- [ ] Document public APIs, compatibility decisions and deterministic examples.
- [ ] Final full `composer cs`, `composer analyse`, `composer test`, and audit of outstanding items.
- [ ] Push completed commits and verify the remote branch.

## Landed units

| Commit | Unit | Upstream evidence |
| --- | --- | --- |
| `817e603` | Tracking checklist and portable quality commands | PHP development environment |
| `c8eda08` | Audio blocks, tracking IDs, cache usage aliases | `7f9a0b89`, `a1915b6c`, `15399af` |
| `4959f29` | MCP output schemas and annotations | `b07fadb0`, `5ef6ab7f` |
| `6843de2` | After-tool execution duration | `47d9b2f7` |
| `e00ac5b` | Per-invocation turn and token budgets | `9c17f2e9`, `840874e1` |
| `dc2367f` | Responses request history, media, failures and truncation | `6d1eda96`, `ff73bd91`, `e03f8644`, `a2f1425c` |
| `a40398c` | Bounded recursive schema normalization | `72b74621` |
| `6d360a9` | MCP loader prefixes and failure isolation | `def3be9b`, `b2662d3d` |
| `3101079` | Unified storage, safe file storage and namespaced keyword search | `1aff2707`, `60fc4433`, `d00fed6a` |
| `56ee27f` | Batch hooks, cancellation, cleanup and early completion | `fd1b985b` |
| `db7bec9` | Gemini reasoning signatures, function IDs and usage | `9a020b71`, `5b7e5867`, `aac15db5` |
| `80d11d3` | Agent and tool tracing, cache usage, content redaction | `2d6e6502`, `5cadef43`, `cd98383d`, `e5ebbd67` |
| `fd97b29` | Signed S3 storage, custom endpoints and pagination | Unified storage S3 implementation |
| `69f5466` | Selective offloading, shared storage and retrieval failures | `6a925de6`, `d7233297`, unified storage migration |
| `5179342` | Provider context limits and utilization estimates | `c84b618a`, `dc10b50d`, `c93666c6`, `0ab57b24` |
| `404841c` | Agent storage, session identity and tracking IDs | `0b296c37`, `1e5ff586`, `130633fc`, `a1915b6c` |
| `2bffe72` | Bounded cancellable sleep tool | `d9f93147` |
| `addea9c` | External cancellation and guaranteed invocation cleanup | `726b71a5`, `0ca278c4`, `e7fd22b6` |
| `b273310` | Versioned model-state snapshots and portable binary sessions | Snapshot/session model-state and binary payload changes |
| `7d62225` | Ephemeral context injection | `a111c5d2` |
| `83a07ed` | Scoped memory search, write and injection management | `713a6de3`, `a111c5d2` |
| `003a6db` | Close failed invocation telemetry spans | `ed05dcff` |
| `668eacd` | Cache strategies, TTLs and session-derived keys | `f34de8c0`, `8e403d78`, `7462908f`, `697c833d`, `d2567ce5` |
| `57cd259` | Snapshot session lifecycle, immutable time travel and redaction | `a059fb91`, `69a465e5`, `6d6c8fce`, `b070786e` |
| `56645d4` | Injection cache-tail counts | `d2567ce5` |
| `05d5234` | Anthropic reasoning, media, native tools, caching and usage | `a0cbf29f`, `651f771b`, `d2d1cd20`, `21b314f0` |
| `10d902f` | File and persistent test memory stores | `51811335`, memory store contracts |
| `e75ae55` | Aggregated memory flushing | Memory store lifecycle and flush contracts |
| `0673633` | Signed Bedrock knowledge base memory storage | `73a2a46a`, memory store retrieval/ingestion contracts |
| `f3f909b` | Bedrock bearer auth, media wire conversion, Nova tool results, and trace-less guardrail redaction | `01a5aadb`, `81bccd84`, `5204f764`, `226a0f24`, `26ee1a11`, `589c395c`, `cab36d0a`, `527ad68a`, `6ab71c61`, `7bf43932`, `5c1247e2` |
| `9f24209` | AWS binary event stream decoding for Bedrock Converse Stream | Bedrock event-stream frames, checksums, truncation, and service errors |
| `8bc33db` | OpenAI-compatible cache/reasoning skips, tool media, vLLM reasoning, SageMaker SSE lines, llama.cpp samplers, and Mistral image/tool names | `83211400`, `20ecff5e`, `36289b8d`, `5c22068c`, `4ca81da5`, `f51718eb`, `9c077c43`, `08d71e5f`, `8423dd30` |
| `28dee3a` | Bedrock Mantle and runtime OpenAI routing, model-prefix base paths, SigV4 bearer tokens, and overflow phrases | `23997288`, `7766a239`, `056f325b`, `9a8349db`, `21b27d40`, `333885bb`, `6c01deef` |
| `62d1575` | Typed model router with fallback and classifier strategies | `26770e17`, `90e05868` |
| `e09e765` | Citation stream aggregation for Bedrock, Anthropic, and OpenAI Responses | `3d31e169`, `47faba09`, `f72cbc85`, `762fba29`, `c23090f0`, `3d03a355`, `1792ddb1`, `b6077a7f` |
| `ecbe5ef` | Message pinning for sliding-window and summarizing conversation managers | `43cc86e8` |
| `75d5b00` | Agent memory manager registration, synchronous flush, and shutdown | `6a2445f6`, `fec04276` |
| `e898d7d` | Durable checkpoint pauses after the model and after tools | `cbd4f03a`, `32b8a092`, `d1f5480e` |
| `6e22dca` | Multiple continuation inputs from after-invocation and before-model hooks | `4705f0c1`, `c186207c` |
| `d4c1d75` | Delegated agent-as-tool completion ends the parent turn | `26ba0782`, `a2761fd2` |
| `6ab9f98` | Cancelled tool resumes keep the pending interrupt | `587efb39` |
| `ad73e47` | Idempotency tokens and unsafe reentrant invocations | `226b3ec8`, `1b6f8a01`, `40c709cb` |

All landed behavior units have focused PHPUnit coverage and pass their style and static analysis checks. Full suite milestones: 296 tests / 1,888 assertions; 320 / 1,965; 342 / 2,067; 353 / 2,111; 386 / 2,215; 421 / 2,344; 442 / 2,409; 449 / 2,434; 454 / 2,458; 462 / 2,488; 473 / 2,544; 481 / 2,575; 485 / 2,606; 491 / 2,624; 497 / 2,665; 503 / 2,711; 507 / 2,725; 509 / 2,745; **517 / 2,781**. `f3f909b`, `9f24209`, `8bc33db`, `28dee3a`, `62d1575`, `e09e765`, `ecbe5ef`, `75d5b00`, `e898d7d`, `6e22dca`, `d4c1d75`, `6ab9f98`, and `ad73e47` pass focused PHPUnit, `phpcs`, and PHPStan, and the full suite. Guardrail image wrapping uses the documented `png`/`jpeg` allowlist because PHP does not load a botocore service model. Media bytes are base64-encoded in the JSON body. `AWS_BEARER_TOKEN_BEDROCK` is read explicitly because this client does not use boto3. OpenAI-compatible document filenames already gained a format suffix before this unit. Cache-point-only messages are omitted. Location sources are skipped. Tool images move to the following user message. llama.cpp sampler fields nested under `extra_body` are hoisted; fields already supplied through `params` stay at the top level. Malformed SageMaker SSE lines are dropped. Mantle region resolution uses the config, then `AWS_REGION`, then `AWS_DEFAULT_REGION`; PHP does not query instance metadata. Mantle bearer tokens are minted with SigV4 query auth, and an explicit `bearerToken` skips minting. An injected HTTP client is still allowed so tests can mock the transport. `LlamaApiModel` stays available and is marked deprecated. `ModelRouter` extends `Model` because PHP has no InvokeModelStage middleware. Each agent invocation gets an id on `StreamOptions`; `prepareModelCall()` selects before token projection, and the same id keeps that model through a tool cycle. A stream call without an id selects again. Events already yielded by a failed candidate stay in the stream, then the replacement model's events follow. A nested router contributes one candidate and does not fail over internally. After a failure, a strategy exception, a decline, or an already-used candidate rethrows the model error. An unresolvable candidate after a failure is consumed and the strategy is asked again; an opening resolve failure propagates. `maxSwitches` of zero rethrows the original error. `modelId()`, config, context window, structured output, and token counts follow the active model, and `ModelDecorator` forwards `prepareModelCall()` and `contextWindowLimit()`. The classifier makes one structured-output call, skips that call for a single candidate, declines when attempts already exist or classification fails, and throws when candidate evidence exceeds its character budget. Its timeout is checked after the synchronous call. Media is rendered as `[Image]`, `[Document]`, or `[Video]`, and guarded text as `[Guarded content]`. The untrusted JSON context escapes `&`, `<`, and `>`. Empty candidate lists, negative switch caps, stateful models, duplicate instances, duplicate reachable models, duplicate names, and non-JSON metadata are rejected. Citation deltas aggregate into a `CitationsBlock`. When a delta carries generated content, that content is kept; otherwise the streamed text is the generated content. `Message::text()` includes that generated text with the same concatenation used for text blocks. Token estimates count citation text at four characters per token. Bedrock requests keep citation location, title, and text source content. Anthropic maps character, page, chunk, web, and search-result locations into that tagged shape, skips unknown locations that have no title or cited text, and replays only the generated text. OpenAI Responses `url_citation` annotations become web locations. Other annotation types are ignored, including file citations, which have no matching location variant. Conversation managers accept `pinFirst` and store `metadata.custom.pinned` on new message copies, because messages are immutable. The first application is remembered by fingerprint, so a later rewritten prefix is not pinned again. Trimming keeps pinned messages and an adjacent tool-use or tool-result partner that shares a tool id. Tool-result truncation skips pinned messages. When every message in the trim or summarize range is pinned, reduction throws and does not retry. Summaries include only the unpinned messages; pinned messages stay beside the summary. Window size must still be at least 1. `AgentConfig` accepts a `MemoryManager` instance. PHP does not wrap a config array, because there is no `MemoryManagerConfig` value type. Passing that manager both as `memoryManager` and in `plugins` throws. A manager supplied only through `plugins` still initializes, but `memoryManager()` stays null and synchronous calls do not flush it. `invoke()` and `resume()` flush in a `finally` block, including after a failure. `stream()` and `streamResume()` do not flush. `shutdown()` flushes the configured manager and is a no-op when none was passed; calling it again flushes again. If flushing throws, that exception propagates and replaces an invocation failure, matching Python `finally` behavior. PHP has no `with` scope, so shutdown is explicit. TypeScript 1.19.0 registers a memory manager and does not flush or shut it down; this unit follows the Python target. `AgentConfig::$checkpointing` pauses tool cycles at `after_model` and `after_tools` with `StopReason::Checkpoint`. Resume with `{"checkpointResume": {"checkpoint": ...}}`. The marker stores position, cycle index, and schema version. Snapshot and app-data fields were removed. Unknown fields are ignored. An incompatible schema throws `CheckpointException`. An interrupt during tools returns `interrupt` and skips the after-tools pause. Cancellation returns `cancelled` instead of a checkpoint. A turn with no tool call does not checkpoint. PHP has no context-manager scope for this pause. `AfterInvocationEvent` and `BeforeModelCallEvent` accept multiple `ContinuationInput` values. Same-role messages merge into the previous message and keep its tracking id and metadata. A sequence that does not end as a complete user turn, including an unfinished tool pair, is abandoned. Inputs registered while the stop reason is `interrupt` wait until a later `end_turn` or `stop_sequence`. Other stop reasons abandon them. Callback exceptions do not replace the agent result. Closing a stream before the input is appended abandons it. Public `resume` text is merged with those follow-ups. `Agent::asTool()` returns an `AgentTool`. `delegate: true` appends the upstream description suffix and, when that tool is the only call in the turn and its result is successful and non-blank, `AgentDelegation` sets `AfterToolsEvent::$endTurn` to the child's content blocks so the parent stops. JSON blocks are encoded as text and citation content is joined. A mixed batch is cancelled before any tool runs. An error or blank result does not end the turn. Structured output skips the early exit. A stateful model rejects a delegation tool at initialization. A child that is already invoking returns an error tool result and is not snapshotted back over the in-flight call. `preserveContext: false` still snapshots immediately before the call and restores afterward. PHP has no tool-stage middleware, so sub-agent stream events stay inside the tool result. A resume cancelled before tools run keeps the pending invocation and interrupt responses, so a later resume can execute the tools. A tool that returns after calling `cancel()` is stored, the interrupt is cleared, and a new prompt is accepted. PHP has no middleware interrupt snapshot. `ConcurrentInvocationMode::Throw` is the default. A duplicate idempotency token does not start a second model loop. If that invocation has already settled, the duplicate receives its result or error and the callback handler is invoked once with the result. An unsettled duplicate raises `ConcurrentInvocationException` instead of waiting, because PHP has one call stack and waiting would deadlock the primary. Tokens compare with strict equality. After the primary finishes, the same token is a new invocation. `UnsafeReentrant` allows nested invocations, ignores tokens, and does not hold the invocation lock, so a recorded direct tool call can run during the invocation. The lock is released only in throw mode. A primary that ends without a result or error settles waiters with `IdempotencyAbortedException`. TypeScript 1.19.0 has no agent idempotency API.

## Validation baseline

The original working tree passed style validation and 285 PHPUnit tests (1,843 assertions) with the previously installed dependencies. PHPStan's parallel worker socket is blocked by the filesystem sandbox; validation needs the approved local process capability or its serial debug mode. Run all final gates against the locked dependencies. The untracked `.phpactor.json` and `build/` predate this work and are excluded from commits.
