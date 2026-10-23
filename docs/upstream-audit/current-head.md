# Current upstream compatibility target

## Target and authority

On 22 October 2026 the catch-up was retargeted from the old release pair to the pushed `main` of [strands-agents/harness-sdk](https://github.com/strands-agents/harness-sdk), pinned for reproducibility at **`823eabffa8a18de92a781697eafb3c221103169e`** (20 October 2026). This was the remote HEAD returned by `git ls-remote` when work resumed.

Both SDK trees **and the separately assembled harness packages** are in scope:

- `strands-py/src/strands/` and its tests.
- `strands-ts/src/` and its tests.
- `harness-py/src/strands_harness/` and its tests.
- `harness-ts/src/` and its tests.

The old targets, Python `c73253db` (`python/v1.57.2`) and TypeScript `91a44787` (`typescript/v1.19.0`), remain useful delta baselines, not compatibility ceilings. At the new HEAD, `git describe` reports `python/v1.61.1-41-g823eabffa8` and `typescript/v1.21.0-51-g823eabffa8`; these describe source ancestry, not new release versions.

**Current upstream behavior takes priority over earlier PHP behavior.** A previous PHP-specific compatibility compromise is not a reason to retain a divergence. Where Python and TypeScript differ, record the chosen source and test the behavior. Do not implement design proposals merely because they are present in `team/designs`. CLI, site, CI, and test-infrastructure changes are not library features, but their SDK/harness dependencies must be considered.

The local reference checkout is `/private/tmp/strands-upstream-20261020`. The previous `/private/tmp/strands-upstream-20261003` checkout no longer exists. Historical blobs in the replacement partial clone may require hydration; current checked-out source and tests are available.

## Implemented current-HEAD units

Commit references and validation milestones are in [upstream-sync.md](../upstream-sync.md). These are bounded units, **not a claim of whole-harness parity**.

| Area | Implemented behavior | Current upstream evidence |
| --- | --- | --- |
| Provider history | Bedrock rejects reasoning the destination family cannot replay; Anthropic drops unsigned thinking; empty formatted messages are omitted | `5cb880559`, `28cc479e1`, `3fcf7e674` |
| Provider endings | `content_filter`/Gemini `RECITATION`, OpenAI `length`, Responses incomplete-reason precedence over pending tools | `c75eb15aa`, `80ed9a023`, `2bd213dfc` |
| Provider metadata | Haiku 5.5 and GPT-6 Sol/Luna/6.1 Sol limits; blank guard-content handling; bounded Mantle dotted GPT-6 prefix | `6d60fdb82`, `02a83fc7d`, `142a4bc27`, `8dbf4d0a7` |
| Thinking recovery | One binding-specific retry, sticky per model ID, preserved caller `block_binding` and beta/header settings, re-signed Bedrock body | `25c2460fe` |
| Stream aggregation | Mixed tool/text/citation/reasoning content at one block stop is retained independently | `c99665b80` |
| Gemini tools | Mixed native/function-tool configuration with server-side invocation reporting | `d485c14ad` |
| Graph scheduling | Whole batches published as dispatched, durable in-flight status, correct fan-in restore frontier, failed-edge pruning | `2ea678aa5`, `109c15b5d` |
| Context | Caller-owned shared stash roots, session deletion protection, first/last/pair boundaries, assistant marker carriers, reasoning-free summarizer input, text-only injection separator | `b340edbbf`, `c03396921`, `47fb500af`, `25c2460fe`, `d8f4b7f64` |
| Storage | Real SQLite FTS5 BM25, namespace-local corpora/keys, internal-file filtering, sandbox I/O routing and incompatible-strategy rejection; memory search fills the requested limit across unreadable hits | current `storage/search/bm25.py`, `207b206ca`, `5600fccb1` |
| Sandboxes | Typed contracts/results/errors; actual local subprocesses, Docker CLI, SSH CLI; filesystem/code execution, timeout partial output, cancellation and cleanup | current Python/TS `sandbox/**` |
| Agent seams | Auxiliary models and component precedence; sandbox configuration/accessor and sandbox-vended tools | `e3d5b4ccb`, `eba4e5a8d`, current Agent sources |
| Authority specs | Immutable axes/presets/specs, schema rendering, pure resolution with omitted/null distinctions | `d87a0718a`, current `multiagent/spec.py`/`spec.ts` |
| Usage | Genuine totals survive canonical persistence and mixed accumulation; cache-aware context sizing survives restore | current `types/event_loop.py::Usage`, `telemetry/metrics.py::_total_prompt_tokens` |
| Public middleware | Registration convenience, context copies, pass-input transformation/history semantics, state forwarding, continuations and resume, structured-output request visibility | `16324308e`, `79b2d336d` |
| MCP | Probe-first negotiation and bounded fallback, metadata, pagination, cancellation forwarding; finalized task lifecycle, validators, routing headers, input fulfillment and bounded cleanup; active trace/baggage injection | `ce9b113ee`, `ab8ff46f1`, `2c3cfe77b`, current task source/tests |
| Telemetry | Execution/Fiber-local scopes, baggage propagation and optional stamping, constructor-attribute precedence; MemoryManager adopts memory span helpers | `900ad33de`, `fbc697768`, `563f57d7a`, current memory instrumentation |
| Vended execution tools | Sandbox-routed `shell` and `python_repl`, structured exit data, partial timeout output and interpreter validation | current `vended_tools/shell`, `vended_tools/python_repl` |
| Cooperative stop | Immediate/deferred cancellation, cancel-message placement, child/Graph signal classification, StopTool and immediate interrupted-attempt span closure | `cf0c6aeee`, current Agent/streaming/stop tests |
| Multiagent follow-ups | Nested Swarm accounting, per-invocation metric deltas, upstream dependency prompt blocks, terminal restores rerun from entry instead of replaying | current Graph/Swarm sources and restore/accounting tests |
| Responses mode | Stateless default accepts automatic context management; explicit construction-time stateful mode retains response-ID chaining | current TypeScript Responses mode/state-write semantics |
| Pure harness layer | Portable defaults/config validation and conversion, exact prompt contract, omitted/empty option distinctions; no assembled Agent factory yet | current `harness-py`/`harness-ts` config/options/prompt sources |
| MCP wire review | Actual newline-delimited stdio interoperability, object-shaped numeric input keys/elicitation content, negotiation included in task deadlines and real transport timeout normalization | upstream TS line-based stdio fixture and v2 schema/deadline tests |

At `918ee4f`, the actual Composer style, analysis and test gates pass: **2,304 tests / 14,524 assertions / one Windows-only skip**, PHP 8.5.12, PHPUnit 13.1.12. Additional completed or in-flight units must be reconciled with the commit log before resuming; do not duplicate them based on this table alone.

## Runtime decisions: evidence, not sequential approximations

See [runtime-feasibility.md](runtime-feasibility.md) for the finite local proof. Amp 3/Revolt 1, WebSocket client 2, and HTTP client 5 are viable on PHP 8.5. True HTTP/2 duplex has been demonstrated, removing the previous assumption that Nova requires an unavailable PHP AWS operation or mandatory FFI.

The intended path is cooperative Fiber tasks, bounded queues, real duplex clients, cancellation and tracked shutdown. **Do not wrap blocking Guzzle callbacks in `async()` and call that concurrent.** The local comparison demonstrated that both synchronous Guzzle and `requestAsync()->wait()` block the event loop. Arbitrary callbacks also cannot be transparently moved to workers without addressing captured/shared state.

This proof does not itself implement bidi, background tasks, AWS signing/framing, or a native audio/device layer. It does not justify marking those behaviors N/A. Guzzle remains the existing ordinary HTTP abstraction; duplex protocols need an additional transport.

## Bidi: refreshed scope

The earlier [bidi-scoping.md](bidi-scoping.md) is historical evidence against Python v1.57.2. These current-HEAD changes supersede parts of its briefs:

- TypeScript still has no bidi tree; Python is the source target.
- `auto_reconnect` has now actually become **`auto_restart`**, including the config key (`7ac70b1b3`). `ConnectionConfig` also has `restart_after_s`; Gemini defaults to 540 seconds.
- Usage is normalized to input/output/total counters and optional input/output token-details categories (text/audio/image/video/cache-read/reasoning). Do not implement the obsolete cumulative-usage or PHP modality-list contract.
- OpenAI emits usage **before** response-stop, validates automatic response/interruption VAD settings, and confirms interruptions (`3973d1cb8`, `e366bba82`, `69b81c882`).
- SnapshotSessionManager supports bidi save-latest strategies `message`, `stop`, and `trigger`; stop strategy also saves **before restart**. Restoring a running bidi agent is rejected (`0f91c9a81`, `583196634`).
- Directory tool watching was removed from bidi; that does not remove the standard PHP tool watcher.

Required order remains: content/event contracts → genuine shared LocalAgent surface → agent/history/grouped-tool/restart lifecycle → real provider framing/transports → telemetry/IO/session integration → final namespace/compatibility cleanup. The shallow experimental transport shells are not a real provider implementation. Device capture/display/native echo cancellation still require an explicit platform/runtime applicability decision, not an automatic headless-only parity claim.

## Remaining implementation and audit work

1. **Delegation:** nested AgentTool interrupts and rehydration; default spec builder; vended subagent/swarm tools; depth/context modes, tool narrowing and child policy propagation. The pure authority specs are only the prerequisite.
2. **Bidi:** all refreshed contracts above, real OpenAI/Gemini/Nova wire protocols, concurrent turn/tool handling, history replay, restart, cancellation, snapshots and telemetry.
3. **Background tasks:** real engine/scheduling, persistence, management tool and synthetic result delivery. Preserve behavior during blocking work; runtime proof alone is not an implementation.
4. **Provider structured output:** full forced/native/auto mechanism fallback, model/schema rejection caches, nullable-enum schema conversion, Anthropic/Bedrock native request fields and thinking-binding retry interaction. Audit the pre-target Bedrock turn-separation retry separately.
5. **Interventions/decisions:** LLM HITL classifier, steering LLM handler, policy-handler inheritance, optional real Cedar runtime, and TypeScript DecisionModel/LLMDecisionModel. Absence from Python is not a reason to ignore a shipped TS feature.
6. **Telemetry:** same-Fiber isolation across suspended Agent generators, cycle-span coverage, agent-level trace/baggage settings and remaining semantic-envelope audit. Existing hooks alone cannot deactivate ambient context at every outward yield.
7. **MCP runtime/transport completion:** progress-driven timeout reset, task-notification subscriptions, complete modern transport negotiation/header behavior and asynchronous in-flight cancellation. Current sync calls only observe cancellation at defined checkpoints; custom transports own their blocking-I/O bounds.
8. **A2A:** remote client parses advertised interrupt DataParts into AgentResult interrupts; finish target-wide protocol audit.
9. **Tools/memory:** FileEditor tab regression, HttpRequest/Notebook target audit, memory extractor/store configuration and asynchronous scheduling parity, remaining SDK/harness tool distinctions.
10. **Assembled harness:** finish model/effort/search/cache resolution, tools/plugins, persistence/memory and intervention assembly, then factory/public exports and deterministic end-to-end examples. The pure config/prompt layer does not assemble an Agent.
11. **Final audit:** revisit every earlier N/A/deviation against this target, public documentation/examples, secret/user-file review, Composer gates, then and only then push and verify the remote head.

## Assembled harness essentials

Current defaults are not simply an Agent constructor alias. The model defaults to `bedrock/global.anthropic.claude-opus-5`; context/effort/cache use `auto`; effective tools derive from `shell`, `read`, `write`, `edit`, `web_fetch`, `web_search`, `programmatic_tool_caller`, and `subagent`. Default Bedrock has no model-native web search, so default selection does not register a search function. Explicit unsupported native search fails; Exa is an explicit alternative, not an automatic fallback.

Sessions and memory default independently to `.agent/sessions` and `.agent/memory`; sessions save on messages, IDs normalize, and resumption is explicit by ID. Todos and environment reminders are ephemeral. Skills discover `.agent/skills` when present. Interventions default off. Background work is enabled with concurrency 4, wait-for-completion true and no execution timeout; subagent work is forced to the background unless the whole facility is disabled.

Harness `read`/`write`/`edit` schemas are not aliases of the old FileEditorTool. Harness web fetch defaults to sandbox `curl`, has a 15-minute cache and optional analysis prompt, unlike the older SDK web-fetch factory. Delegate inheritance deliberately differs from copying every root Agent option: sessions are off, memory is recall-only, policies/sandbox are inherited, and the context/preset/depth contract is explicit.

**Programmatic tool calling is a security-sensitive prerequisite.** Both harnesses pin Monty 0.0.23, a restricted Python VM without ambient host access. Do not substitute `eval`, unrestricted Python/PHP, or ordinary sandbox code execution and claim equivalent safety. Viable routes are the official framed protobuf worker protocol, a trusted pinned Python/Node Monty sidecar, or a Rust adapter. Worker distribution, callback authorization/concurrency, value conversion, cancellation and limits remain implementation work. Inner calls must use the gated tool executor; the existing direct Agent callTool shortcut does not reproduce policy hooks.

## Validation boundaries

All new public behavior needs deterministic PHPUnit coverage. Run focused gates as units land, then the whole Composer gates after integration. Docker/SSH arguments and filesystem routing have deterministic runner tests and local shell emulation; no live daemon/server was exercised. Windows-only execution tests are skipped on macOS, and Windows descendant cleanup is explicitly best effort. The local environment is **not security isolation**. Real BM25 requires optional PDO SQLite with FTS5; there is no silent keyword fallback.

`CATCH_UP_PROGRESS.md` is a local handoff and **must never be staged**. Existing `.phpactor.json` and `build/` are user files and remain untouched. Commits are authorized; pushing is deferred until complete parity and final audit, not merely a green test run.
