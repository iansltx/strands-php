# SDK catch-up handoff

Stopped on 3 October 2026 because the user was low on monthly usage. The catch-up is **incomplete**. Nothing has been pushed. The next session should continue from the context-manager framework below. Do not redo the landed units, and do not push until the entire catch-up and final audit are complete.

## Resume here

1. Read this file, `AGENTS.md`, and [docs/upstream-sync.md](docs/upstream-sync.md).
2. Inspect `git status` and the commit log. The last implementation commit is `ad73e47` (idempotency tokens and unsafe reentrant invocations). Work is on `main` in `/Volumes/Code/CH/strands-php`. Origin is `git@github.com:iansltx/strands-php`.
3. The only pre-existing untracked files are `.phpactor.json` and `build/`. Leave them alone and stage explicit paths. There are no uncommitted SDK changes at this stop.
4. Start at **Next implementation work → Agent, conversation and context framework, item 5** (context manager). Item 6 (middleware) follows it. Provider items 1–6 and agent items 1–4 are landed.
5. Continue committing tested units. Push only when the entire catch-up and final audit are complete. A green suite does not establish upstream feature parity.

The user authorized sustained implementation, commits as tested units land, and a final push. Do not ask for that authorization again. Resume when a new session is directed to continue this catch-up.

### Landed since the previous handoff

| Commit | Behavior |
| --- | --- |
| `d4c1d75` | Delegated agent-as-tool completion ends the parent turn |
| `6ab9f98` | A resume cancelled before tools run keeps the pending interrupt |
| `ad73e47` | Idempotency tokens and `UnsafeReentrant` invocations |

Decisions that must stay: an unsettled duplicate token throws `ConcurrentInvocationException` instead of waiting, because PHP has one call stack. Tokens use strict equality. `UnsafeReentrant` does not hold the invocation lock. A sole successful delegation tool sets `AfterToolsEvent::$endTurn`. Sub-agent stream events are not unwrapped. PHP has no middleware interrupt snapshot.

## Upstream targets and migration

| SDK | Baseline | Target available on 3 October 2026 |
| --- | --- | --- |
| Python | `python/v1.41.0`, `64a6862b8c3053368544a78d4c1c6c31d560d258` | `python/v1.57.2`, `c73253db35f6ec1507f8c625b4341ab985de75d2`, released 1 October |
| TypeScript | `typescript/v1.3.0`, `61db42875eaa44f9c91790b030f0813e62af5010` | `typescript/v1.19.0`, `91a44787aa6011a2fe45f8383304504a8099c7e9`, released 22 September |

PHP started at `b91d286` (29 May 2026); most baseline behavior came from `d775eda` (25 May). Original upstream repositories were `strands-agents/sdk-python` and `strands-agents/sdk-typescript`. The monorepo is now [strands-agents/harness-sdk](https://github.com/strands-agents/harness-sdk). Python history survives the repository rename and path move; TypeScript history was imported. SDK package paths are `strands-py/` and `strands-ts/`.

Migration evidence: `babc25c4` prepared directories on 26 May; `ea31f486` / `edcaf292` imported TypeScript history on 28 May; `5e7ba421` synced it on 29 May; `fe8468e3` was a later sync on 2 June. See the [migration announcement](https://github.com/strands-agents/harness-sdk/issues/2286) and [release listing](https://github.com/strands-agents/harness-sdk/releases). Trace old paths as well as new package paths when reviewing history.

The existing upstream clone is `/private/tmp/strands-upstream-20261003`. It is a partial clone with all release tags/history and a sparse checkout of `strands-py`, `strands-ts`, and `team`, currently at the Python target. Historical blobs may require a network fetch. Re-create it from the public monorepo if the temporary directory disappears.

**Audit TypeScript against its own release.** The Python target tree contains TypeScript commits after TypeScript 1.19.0. Some audit logs also include branch-only commits. Use `git merge-base --is-ancestor <change> <language-target>` and inspect package-specific source before deciding that a change is required. Do not silently adopt every `--all` history entry. Ignore documentation/CI/harness/CLI changes unless they affect SDK behavior. Language-specific adapters need a PHP equivalent or a recorded applicability decision; do not add placeholder implementations.

## Validation and environment

- PHP 8.5.7 and Composer are available. Public APIs target PHP 8.5+, use strict types, repository PSR-12 rules, and PHPStan level 8 with the existing baseline. Do not add baseline entries to conceal new errors.
- Development dependencies were restored from the existing `composer.lock`. PHPUnit is **13.1.12**, rather than the previously installed 12.5. The lockfile was not changed.
- `composer cs` and `composer analyse` last passed as whole-tree gates at the earlier October 3 checkpoint (**421 tests / 2,344 assertions**). They were not re-run against the whole tree at this stop.
- After `ad73e47`, focused `phpcs` and PHPStan passed on the changed files, and `php -d xdebug.mode=off vendor/bin/phpunit --no-coverage` passed with **517 tests / 2,781 assertions**.
- Each landed unit in this session passed its focused PHPUnit tests immediately before committing. The documentation commit does not change the validated PHP tree.

Required gates remain:

```sh
composer cs
composer analyse
composer test
```

PHPStan's parallel local worker socket is denied by the default sandbox. Its full command was run with approved escalation. For focused serial checks without the socket, use `php -d xdebug.mode=off vendor/bin/phpstan analyse --debug --no-progress <changed-files>`. Do not mistake a sandbox socket failure for a code failure. Git writes to `.git` also required escalation; unit commits have been approved. Public upstream fetches and dependency installation needed approved network access. No automatic approval rejection remains unresolved.

Composer install, if needed: `COMPOSER_CACHE_DIR=/private/tmp/strands-composer-cache composer install --no-interaction --prefer-dist`. Composer quality scripts were made portable by removing a Linux-only `nproc` shell dependency. Use deterministic fake models and Guzzle mock handlers; no live provider tests were introduced.

## Completed behavior and boundaries

The full commit ledger is in [docs/upstream-sync.md](docs/upstream-sync.md). Implemented units include:

- Immutable audio blocks; message tracking IDs preserved across agent/history rewrites; additional cache token aliases.
- MCP output schemas/annotations, loader server prefixes and failure isolation, bounded recursive schema normalization.
- Per-invocation turn/token budgets; tool duration; batch hooks, cancellation, early completion, external cancellation signals, retry interruption, and guaranteed invocation cleanup.
- OpenAI Responses history/media formatting and provider failures; Gemini reasoning/signatures, function names/IDs, and usage accounting.
- Model context limits and utilization estimates; cache strategy/TTL/key options, session-derived provider cache keys, and Bedrock cache placement before dynamic content.
- Anthropic native server tools, reasoning/signatures, media validation, caching boundaries, and cached input totals.
- Agent/tool telemetry spans, semantic token attributes, content redaction, and failure cleanup.
- Unified storage with memory/file/S3 backends, namespacing and keyword search; signed S3 requests and pagination; selective offloading and retrieval errors.
- Agent storage/session identity; portable binary session encoding and versioned model-state snapshots.
- Snapshot session lifecycle, UUIDv7 immutable history, latest-save strategies, time travel, partial restore, malformed snapshot handling, and rewriting saved tracked messages on guardrail redaction.
- Ephemeral context injection and cache-tail counts; scoped memory manager search/write/injection, aggregated flushing, file/test stores, and signed Bedrock knowledge base retrieval/ingestion.
- Bounded, cancellable sleep tool.

Most checklist families are still unchecked because these units do not finish the family. In particular, the new context strategy framework, memory extraction, modern bidirectional SDK, sandboxes, background tasks, and multi-agent/A2A catch-up are not complete. Typed model routing is landed in `62d1575`.

## Preserved evidence and unapplied drafts

These files are committed so takeover does not depend on temporary directories or agent transcripts:

| File | Contents |
| --- | --- |
| [docs/upstream-audit/providers.md](docs/upstream-audit/providers.md) | Provider/message/model findings and historical change lists |
| [docs/upstream-audit/agent-core.md](docs/upstream-audit/agent-core.md) | Agent/hooks/conversation work breakdown and upstream references |
| [docs/upstream-audit/tools-integrations.md](docs/upstream-audit/tools-integrations.md) | Tools, MCP, telemetry, retry, memory and vended integrations audit |
| [docs/upstream-audit/infrastructure-history.txt](docs/upstream-audit/infrastructure-history.txt) | Session, multi-agent, A2A, checkpoints and bidi history |
| [docs/upstream-audit/framework-history.txt](docs/upstream-audit/framework-history.txt) | Storage, memory, sandbox, interventions and background history |
| [docs/upstream-audit/drafts/agent-memory.patch](docs/upstream-audit/drafts/agent-memory.patch) | Draft Agent memory manager getter/convenience/shutdown/automatic flush integration |
| [docs/upstream-audit/drafts/conversation-pinning.patch](docs/upstream-audit/drafts/conversation-pinning.patch) | Draft pinning-aware conversation managers |
| [docs/upstream-audit/drafts/conversation-utils.patch](docs/upstream-audit/drafts/conversation-utils.patch) | Draft document/media/text truncation improvements |
| [docs/upstream-audit/drafts/bedrock-payload.py.txt](docs/upstream-audit/drafts/bedrock-payload.py.txt) | Incomplete scripted draft for Bedrock payload/auth/guardrail changes |

The audit gap statements describe the state when written and can be stale; reconcile them with landed commits. The four drafts have not been applied or tested and may have stale context. They do not include a complete test unit. The Bedrock script is preserved as text to discourage running replacements blindly. Review source and upstream tests, then implement and test a coherent unit.

## Next implementation work

### Providers and routing

1. Bedrock request/auth/guardrail conversion is landed in `f3f909b`. Guardrail image formats are the documented `png`/`jpeg` allowlist. Media bytes are base64 on the JSON wire. Bearer auth reads the constructor key, then `AWS_BEARER_TOKEN_BEDROCK`.
2. AWS binary EventStream decoding is landed in `9f24209`. Valid frames, checksum failures, truncated frames, service exceptions, and context-overflow classification are covered. JSON and SSE bodies are unchanged.
3. OpenAI-compatible document filenames, tool media, cache-point skipping, vLLM reasoning, SageMaker batched SSE lines, llama.cpp top-level samplers, trailing usage, and Mistral image/tool-name formatting are landed in `8bc33db`. The native Mistral HTTP client already existed.
4. Bedrock Mantle and bedrock-runtime OpenAI routing, nested model prefixes, SigV4 bearer tokens, and the Mantle/vLLM overflow phrases are landed in `28dee3a`. `LlamaApiModel` remains and is marked deprecated. PHP resolves regions from config and environment variables, and allows an injected HTTP client.
5. Typed ModelRouter, fallback, and classifier strategies are landed in `62d1575`. `ModelRouter` extends `Model`. An invocation id keeps the selected model through a tool cycle. Events already yielded by a failed candidate remain in the stream. A nested router contributes one candidate and does not fail over internally. The classifier timeout is checked after its synchronous call.
6. Citation stream aggregation is landed in `e09e765`. Bedrock, Anthropic, and OpenAI Responses emit citation deltas, and the aggregator builds a `CitationsBlock` whose generated text remains available from `Message::text()`.

### Agent, conversation and context framework

1. Conversation pinning is landed in `ecbe5ef`. `pinFirst` and `metadata.custom.pinned` keep messages, including an adjacent tool pair, through sliding-window and summarizing reduction. A fully pinned range throws instead of retrying. The truncation draft's extra document, video, and JSON placeholder handling is not in this unit.
2. Agent memory manager registration, synchronous flush, and shutdown are landed in `75d5b00`. `invoke()` and `resume()` flush in `finally`. Streaming does not. A flush failure replaces an invocation failure. A manager passed only through `plugins` is not auto-flushed. PHP accepts a `MemoryManager` instance and does not wrap a config array.
3. Durable checkpoint loop integration is landed in `e898d7d`. Tool cycles stop at `after_model` and `after_tools` and resume from the marker. Interrupt and cancellation take precedence. The marker is not a session snapshot. Snapshot and app-data fields were dropped.
4. Multiple continuation inputs are landed in `6e22dca`. Delegated agent-as-tool completion is landed in `d4c1d75`. A sole successful delegation tool ends the parent turn with the child's content. Mixed batches are cancelled, blank and error results continue, and stateful models reject delegation. PHP does not unwrap sub-agent stream events. A resume cancelled before tools run keeps the pending interrupt (`6ab9f98`). A finished tool clears it. PHP has no middleware interrupt snapshot. Idempotency tokens and `UnsafeReentrant` are landed in `ad73e47`. An unsettled duplicate on the same call stack throws instead of waiting. Cross-thread join is not provided.
5. Implement the separate context manager framework: presets, utilization-based compaction, offload/drop/truncate/summarize strategies, agentic mode/tools, retrieval and durable stash, Agent integration, and session persistence. Existing ContextOffloader is a different feature. Refs: `4ba1f198`, `7ccf7339`, `fbfd898c`, `bc379952`, `e3f3ee49`, `08ed4cfd`, `a8b1b90a`, `9248cab3`, `bebf3e83`, `1f059ff8`, `3f2ee2fe`, `bea15fe2`.
6. Implement middleware stage chains and intervention semantics, including tool-stage wrapping and handler-raised interrupts regardless of on-error policy. Hooks alone do not provide the full contract.

### Tools, memory, MCP and telemetry

1. Memory extraction is absent: typed config/triggers, default trigger, model extractor, batching/retry/coordinator, sequence numbers, and lifecycle persistence. Main refs: `713a6de3`, `6f9cae05`, `e050fc8b`, `6a2445f6`, `fec04276`. Memory manager search/write/injection and stores are implemented.
2. Add WebFetch, MCPRouter, A2A client, HandoffToUser, GoalLoop, and sandbox-routed Shell. Preserve deprecated Bash behavior and include exit code/partial timeout output. FileEditor tab preservation needs regression evidence. Audit existing HttpRequest/Notebook against target changes.
3. MCP remaining audit: OAuth HTTP transport and framing; per-call cancellation/progress; server/discover; list-change cache refresh; input-required flows for prompts/resources; disconnect wake-up behavior. Some protocol/task support is already present; inspect before rebuilding it. TypeScript MCP 2.0 swap and other changes after its target must not be inferred required merely from the Python checkout.
4. Review Telemetry Meter bounded history, memory instrumentation, retry cancellation and semantic-only environment settings. Existing invocation and tool spans are covered; multi-agent span semantics remain in the infrastructure backlog.

### Infrastructure, multi-agent and A2A

1. Harden legacy FileSessionManager against symlink traversal and unsafe IDs/snapshot paths (`8658b9e0`). New LocalFileStorage has guards, but the old FileSessionManager does not automatically inherit them. Validate canonical root/parents/targets for reads/writes/lists and safe deletion; test that an external directory is never touched. Review S3SessionManager pagination.
2. Extend snapshot session lifecycle to Graph/Swarm (`5d5ffd2b`) and persist/restore context stash. Current SnapshotSessionManager is Agent-only. Review orphaned tool pairs at every index, redaction across legacy persisted copies, binary payloads, multi-agent scope validation, and shared-manager manual APIs.
3. Graph/Swarm audit: Graph currently follows its first matching `nextEdge()` and requires comparison with upstream DAG fan-out/join behavior. Include edge condition invocation state (`a92502f5`), failed node statuses (`7b37466d`), reasoning filtering in dependencies (`42b4c815`), fan-in resume and bypassed siblings (`b0ff5ef3`, `3755b689`), shared context/accounting persistence (`ba37a272`), cached token accumulation (`606e1b84`), swarm crash/handoff resume (`7741ecd2`), repeated handoffs, result string formatting (`8b1f5372`), plugin lifecycle, and finalize-before-yield (`3d4cf9a1`).
4. A2A: factory-based isolation per caller/context (`398343fa`, `403d8784`), native model_state snapshots (`f133bbf8`), agent card URL (`5afa2901`), interrupt round trips (`aae087d6`), and status.message fallback when artifacts are absent (`7f2b0c5e`). Add deterministic protocol tests.
5. Bidirectional streaming still uses the old `Experimental/Bidi` implementation. Port the production namespace with compatible old aliases where appropriate, shared Model/LocalAgent contracts, explicit model IDs/config, grouped content/tool calls, text/reasoning/transcript completion events, tool history, restart and late tool delivery, user-speech handling, cancellation, storage/snapshots, lifecycle hooks, usage/telemetry, and console I/O. Do not stop at namespace aliases. This is a major unfinished subsystem; infrastructure history lists its many changes.
6. Sandbox is absent. Implement typed core/results/errors and real local/POSIX, Docker and SSH execution, filesystem access, timeouts with partial stdout/stderr, lifecycle, and Agent/tool integration. PHP subprocess/fake runner tests should be deterministic. Refs: `fb4a2e41`, `5f4257f8`, `fa2c75d2`, `1b8cd9ff`, `bd4020f8`.
7. Background tasks are absent. Implement typed statuses/task manager/engine, scheduling and persistence, Agent integration and result delivery through the registered management tool. Define PHP cooperative/process execution semantics clearly rather than introducing stubs. Refs: `726478d0`, `42e5a61b`, `c1d5e4ef`, `45c2ffd3`.
8. Add the BM25 search strategy (`495d1540`) using a real supported implementation; only keyword search is implemented. Integrate sandbox storage where upstream requires it.

## Final completion criteria

Maintain the on-disk checklist and land each coherent behavior unit with relevant deterministic PHPUnit coverage, PSR-12 validation, and PHPStan checks. Do not repeatedly broaden tests after already passing checks without a new change or unresolved concern.

Before completion, reconcile the release/source audit with a disposition for every SDK behavior change: implemented, already covered with evidence, outside the pinned target, or language-specific with a justified PHP decision. Update README/public API examples and compatibility notes. Run all three final gates, inspect the diff/status for user files or secrets, and push the completed branch to origin. Verify the remote head. None of those completion steps should be marked done merely because this checkpoint was requested.

The former subagents (`agent_core`, `providers`, `tools_integrations`, all 6.1 Sol) errored when workspace credits were exhausted; they are not doing background work. Their ready edits are committed and their important research/drafts are preserved above. New delegation should partition file ownership explicitly, keep commits serialized, and avoid restarting completed units.
