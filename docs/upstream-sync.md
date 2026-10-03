# Strands SDK upstream catch up

This checklist tracks the PHP SDK catch-up from its May 2026 implementation to the upstream SDK releases available on 3 October 2026. Each implementation unit needs deterministic PHPUnit coverage, code style validation, PHPStan validation, and a separate commit. Push only after the implementation and final audit are complete.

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

All landed behavior units have focused PHPUnit coverage and pass their style and static analysis checks. Full suite milestones: 296 tests / 1,888 assertions; 320 / 1,965; 342 / 2,067. The offloader follow-up additionally passed 4 focused tests / 10 assertions. Latest complete full-suite milestone remains 342 until the next gates finish.

## Validation baseline

The original working tree passed style validation and 285 PHPUnit tests (1,843 assertions) with the previously installed dependencies. PHPStan's parallel worker socket is blocked by the filesystem sandbox; validation needs the approved local process capability or its serial debug mode. Run all final gates against the locked dependencies. The untracked `.phpactor.json` and `build/` predate this work and are excluded from commits.
