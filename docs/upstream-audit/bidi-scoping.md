# Bidi production namespace — scoping report

Written 4 October 2026, after the item-5 scoping pass. Sources: upstream Python at `python/v1.57.2` (`c73253db`), PHP tree at `41e2051`, two read-only comparison passes (agent/types/hooks/telemetry/async; models/io/audio/console). This file is the durable evidence; the per-gap details below are the basis for future unit briefs.

## Headline findings

1. **TypeScript has no bidi subsystem.** There is no `strands-ts/src/bidi` and nothing bidi-shaped under `strands-ts/src/experimental`. The Python `strands/bidi/**` (7,731 lines) is the sole port target. This resolves the plan's "audit TypeScript against its own release" instruction for item 5: there is nothing to audit.

2. **The graduation commit is a move, not a feature.** `8dbc128e` ("graduate bidirectional streaming API") moved `experimental/bidi` → `bidi`; for the scoped subsystems the delta is import-path rewrites and docstring path updates only. The behavioral deltas in the window live in three follow-ups:
   - `2da3a696` — **behavioral**: `BidiBargeInEvent` lost its `reason: user_speech|error` payload (now zero-arg); the barge-in hook lost `reason`; `BidiConnectionStopEvent.reason` narrowed from five values to `Literal["user_request"]`.
   - `4dfeca8c` — rename only (`_ReconnectTimer`→`_RestartTimer`; the `auto_reconnect` config key was NOT renamed).
   - `a9a62d4e` — tool execution internals made private (no public `tool_executor` param/attributes).
   PHP encodes the **pre-`2da3a696`** contract (`BidiInterruptionEvent` with reason, five-value close reasons), so adopting the production contract is a wire break for PHP events, not just renames.

3. **PHP's bidi is a different and much shallower design, not an older port.** Upstream has **no transport abstraction** — each provider implements its wire protocol inline against its SDK. PHP's `BidiTransport`/`AbstractTransportBidiModel`/`AbstractProviderBidiTransport` trio is a divergent design whose per-provider transports are 13-line closure-injection shells. **No wire-protocol code exists in PHP at all**: no handshakes, no send-side framing, no history replay, no restart with preserved state, no timeouts. PHP models are receive-side converters only (OpenAI closest to real wire event names; Gemini parses an invented schema with synthetic tool ids; Nova has PHP-only `turn_detection` config with no upstream basis).

4. **Event contract divergence is the foundation gap.** 13 of 24 upstream output events are missing (audio/text/reasoning/transcript start-delta-stop triads, completed-block events, connection warning, response stop, barge-in, tool-use group). Upstream threads `content_id` through every stream family; PHP has a flat `isFinal` flag and no stream identity. Every other subsystem (loop history lifecycle, console rendering, audio validation, provider conversion) consumes this contract.

5. **Three runtime decisions gate the port.** PHP's synchronous model cannot host upstream's asyncio design as-is, and Guzzle PSR-7/18 cannot hold a duplex session:
   - **R1 — concurrency model**: upstream = background reader task + bounded queue + concurrent tool groups + send gate. PHP options: (a) keep sequential/pull semantics as the documented contract, (b) Fibers (amphp/Revolt-style) task groups, (c) worker processes. Option (a) makes proactive restarts, late tool delivery, and concurrent tool groups unportable; the reactive half of restarts ports under all options.
   - **R2 — wire transports**: OpenAI/Gemini need a duplex WebSocket client (pawl/ratchet or amphp/websocket); Nova needs HTTP/2 duplex eventstream (the AWS PHP SDK has no `InvokeModelWithBidirectionalStream` — an eventstream-over-HTTP/2 client via FFI or manual framing is the highest-risk unknown). No PHP code can land or be tested against real wire shapes until this is chosen.
   - **R3 — device/console/audio-processing scope**: microphone/speaker capture (PyAudio), interactive keyboard + Rich live display (prompt_toolkit), and WebRTC AEC/NS/AGC (`pywebrtc-audio`) have no PHP equivalents. Recommendation on record: treat PHP's current byte-stream shape as the supported "headless" contract, port the portable semantics (output format validation, console block lifecycle routing, AEC interface seams), and mark device layers as host-app territory with recorded applicability decisions.

## Structural contract gaps (port order)

**T1. Event vocabulary migration** (Types/) — adopt upstream's 24-event union with `content_id` triads, `BidiBargeInEvent` (zero-arg), `BidiConnectionStopEvent(reason: user_request)`, `BidiResponseStopEvent`, `BidiToolUseBlocksEvent` (complete group), reasoning streams, `BidiContentMetadata`/`BidiToolMetadata` history shapes (`metadata.custom.bidi.kind/status`), and `BidiMessage`/`BidiContentDelta` input types. Breaking change for every provider model, consumer, and `BidiEvent::fromArray()`. Everything else is downstream of this.

**T2. Agent contract** (Agent/) — `LocalAgent`-equivalent interface replacing the reflection-built `StandardAgent` shim in `ToolExecutor` (ToolExecutor.php:142-204); cancellation (`cancel()` + token checked after tool groups, results recorded but not sent, receive ends via `user_request` stop); snapshots (`BIDI_SNAPSHOT_FIELDS`, session preset, allowed while started, restore sent on next start); `session_id`; multi-block ordered sends; `_update_message` (tracking-id, strict/non-strict) + `MessageUpdatedEvent`; stop always runs teardown; `stop_all` error-aggregating teardown; model-id string/None resolution.

**T3. Loop behaviors** (Agent/BidiAgentLoop.php) — streaming-content lifecycle: reserve a pending history message on every stream start, update in place to complete on stop, mark incomplete on connection end with `"[Transcript unavailable.]"` for transcripts; emit completed-block events after stop; tool groups (`BidiToolUseBlocksEvent` batch with pre-execution `tool_dispatch` history pair); turn accounting (awaiting-response latching on user send and user transcript start; cleared on response stop; ended by barge-in) feeding `turn_interrupted`; restart with `reason: timeout|scheduled`, `auto_reconnect` opt-out (surface `ConnectionTimeoutError` instead of restarting), `Restartable` provider protocol, before/after restart hooks with reason, restart event emitted before swap; usage accumulation with `usage_is_cumulative` and cross-restart baseline folding; tool retry via `AfterToolCallEvent.retry`.

**T4. Provider models** (Models/) — per provider: handshake construction (Nova `sessionStart`/`promptStart`+voice+tools+system triple; OpenAI `session.update` with server-VAD defaults and the `create_response`/`interrupt_response` requirement; Gemini live config with sliding-window compression, transcription toggles, resumption handle); send-side framing (Nova contentStart/End sequencing with lazy audio open + flush and native toolResult triples + cross-connection results-as-text with 30s idle bound; OpenAI conversation.item.create/input_audio_buffer.append/function_call_output + response.create gating; Gemini send_client_content/send_tool_response/send_realtime_input); history replay (Nova 50KB/200KB backwards caps + leading-USER rule; OpenAI 32-char call_id map + orphan-result skipping; Gemini initial-history gating, skipped on Vertex); restart with preserved state (Nova `_tool_uses` registry; OpenAI pending-tools snapshot + re-anchor message; Gemini resumption handle with GoAway + `_try_resume` fallback); receive conversion matrices (Nova contentStart/End state machine — PHP's barge-in likely never fires on real wire data; OpenAI text-vs-transcript separation — PHP merges them; Gemini real wire schema — PHP parses an invented one, has zero usage mapping, no reasoning, no turn bracketing). Upstream provider tests (~185 functions, ~7,900 lines) are the spec; PHP's current transport-level doubles cannot exercise any of this — SDK-boundary doubles are required.

**T5. IO, console, telemetry** (IO/, new telemetry helper) — output format validation (reject audio deltas mismatching playback config); console event-routing semantics portable regardless of terminal library (block lifecycle keyed by content_id, show_* filters, restart/stop completes all blocks, stop flushes partial content); bidi telemetry helper (session/connection/response/restart/tool spans, TTFA, barge-in span event, token attributes) over PHP's existing tracer; AEC interface seams (10ms framing, far-buffer overflow/clear, resampling) as ported logic without the native processor. Device capture, interactive keyboard, live display: N/A per R3.

## Recommended unit sequence

With sequential semantics (R1a) and the recommendation to treat PHP bidi as headless (R3), briefs can proceed in this order; each lands independently behind T1:

| # | Unit | Files | Blocked by |
| --- | --- | --- | --- |
| 1 | T1 event vocabulary + content/tool metadata shapes | `src/Experimental/Bidi/Types/**` (or new namespace), `BidiEvent` factory | decisions R1/R3 |
| 2 | T2 agent contract (LocalAgent interface, cancellation, snapshots, message updates, stop semantics) | `Agent/**`, `Experimental/Bidi` hook classes | 1 |
| 3 | T3 loop behaviors (stream lifecycle, tool groups, turn accounting, reactive restart, usage) | `Agent/BidiAgentLoop.php`, `ToolExecutor.php` | 1, 2 |
| 4 | T4 provider port: OpenAI (real wire client once R2 chosen; else conversion + framing behind an interface) | `Models/**` | 1, 2, R2 |
| 5 | T4 provider port: Gemini (real wire schema + conversion matrix + resumption) | `Models/**` | 1, 2, R2 |
| 6 | T4 provider port: Nova (contentStart/End state machine, native framing, cross-connection tools) | `Models/**` | 1, 2, R2 |
| 7 | T5 telemetry + IO/console semantics | telemetry helper, `IO/**` | 1 |
| 8 | Namespace move `Experimental\Bidi` → production with old aliases, applied last | tree-wide aliases | 1–7 |

The namespace move is deliberately LAST: doing it first would alias an unfaithful contract, which is exactly what the plan warned against.

## Open applicability questions to record in the final audit

- asyncio task group/pool/queue/send gate/generation fencing → R1 decision (recommended: sequential, documented).
- `websockets` client, `google-genai` Live client, `aws_sdk_bedrock_runtime` CRT duplex stream → R2 decision (per-provider client strategy; Nova is the highest-risk).
- PyAudio capture, prompt_toolkit keyboard, Rich display, `pywebrtc-audio` AEC → R3 decision (recommended: headless contract; portable semantics only).
- PHP-only Nova v2 model ids + `turn_detection`/`endpointingSensitivity` validation (NovaSonicBidiModel.php:18-20,224-249) — no upstream basis; keep-as-extension or drop.
- PHP-only events (`BidiToolStreamEvent`, `BidiToolResultEvent`, `BidiToolResultMessageEvent`, `BidiErrorEvent`, `BidiResponseCompleteEvent.stopReason`) — upstream represents these as shared agent-side events or raised exceptions; drop-or-map decision during T1.
- Error channel: upstream receive raises (`ConnectionTimeoutError`, transcription failures) vs PHP yielding Throwables/error events — must be settled with T1.
- Role normalization: upstream coerces unknown transcript roles to `"user"`; PHP throws — adopt upstream's lowest-trust fallback.
- Shared vs bidi-local hook classes: upstream reuses standard agent hook types so one provider serves both agents; PHP bidi hooks are distinct classes.