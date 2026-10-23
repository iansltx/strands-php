# PHP concurrent/duplex runtime feasibility

## Scope

A finite local spike on PHP **8.5.12** verified an Amp/Revolt path for current upstream `823eabffa8a18de92a781697eafb3c221103169e`. No live model provider, AWS credentials, production endpoint, or project dependency change was involved in the proof.

Temporary project: `/private/tmp/strands-runtime-spike-20261020`. Scripts: `runtime.php`, `network.php`, `worker.php`, `fixture.cjs`, and `run.py`. Evidence: `results.txt`, `wire.jsonl`, `platform.txt` and the temporary Composer lock. Temporary files may disappear; the observed contracts below are the durable outcome, not a claim that production integration exists.

## Versions actually tested

| Package | Version |
| --- | --- |
| amphp/amp | 3.1.3 |
| revolt/event-loop | 1.0.9 |
| amphp/websocket-client | 2.0.2 |
| amphp/http-client | 5.3.6 |
| amphp/websocket | 2.0.4 |
| amphp/byte-stream | 2.1.2 |
| amphp/pipeline | 1.2.7 |
| amphp/socket | 2.4.1 |
| amphp/process | 2.1.0 |
| guzzlehttp/guzzle (comparison only) | 7.16.0 |

`composer check-platform-reqs` passed. PHP tests ran with `error_reporting=-1` without reported compatibility warnings. These are proof versions, not a promise to upgrade unrelated SDK dependencies to them.

## Verified behavior

1. **Cooperative concurrency:** producer/consumer Fibers exchanged ordered messages through a bounded queue while an independent timer cancelled another suspended task.
2. **Embedding:** an existing Revolt host dispatched a callback which awaited a library-created Future while the host heartbeat kept running. Recursive `EventLoop::run()` throws `Error: The event loop is already running`; libraries must not assume they own or can nest the loop.
3. **WebSocket duplex:** independent sender/receiver Fibers and a local fixture produced `SERVER_FIRST → send ONE → ACK:ONE → send TWO → ACK:TWO`.
4. **HTTP/2 duplex:** a local TLS fixture, verified with its generated certificate as CA, negotiated ALPN `h2`. On one connection/stream, with no Content-Length:
   - PHP supplied `first\n` without completing its upload queue.
   - The server sent response headers and `READY\n` before request end.
   - PHP read that response, then supplied `second\n`.
   - The server received it on the same stream and sent `ACK_SECOND\n`, which PHP read while upload remained open.
   - Only then did PHP complete the queue; the server observed request end and sent `DONE\n`.

The HTTP/2 result proves interleaving, not buffered response delivery after upload completion. The finite runner owns/reaps its local server and workers; all test processes have bounded lifetimes.

## Actual APIs and integration constraints

- `Amp\async(Closure, ...): Future` and `Future::await(?Cancellation): mixed`, not an invented generic Awaitable API.
- Unknown-length request bodies use `StreamedContent::fromStream($readable, null)`.
- The tested HTTP/2 implementation reads the **first request-body chunk before sending headers** (`Http2ConnectionProcessor` around lines 1013 onward). Supply an initial protocol frame; waiting for server input before producing any body can deadlock.
- HTTP/2 upload runs separately from response-awaiting. Nova signing, AWS event-stream encoding/decoding, provider session state and recovery remain separate work.
- Embedding was proved for Revolt, not automatic interoperability with unrelated event loops.
- Cancellation is cooperative. It does not forcibly interrupt an arbitrary blocking user callback.

## Blocking-work comparison

Two local HTTP operations each delayed 150 ms:

| Dispatch | Total | 20 ms heartbeat observed at | Server peak concurrency |
| --- | ---: | ---: | ---: |
| Guzzle request inside Amp Fibers | 337 ms | 337 ms | 1 |
| Guzzle requestAsync()->wait() inside Amp Fibers | 320 ms | 320 ms | 1 |
| Amp HTTP client | 175 ms | 24 ms | 2 |
| Guzzle in two Amp-managed processes | 336 ms | 24 ms | 2 |

Timings are observations, not performance thresholds. Process startup added overhead but isolated blocking work and preserved host responsiveness. **Fibers alone do not make Guzzle or arbitrary tools asynchronous.**

## Reproduction while temporary artifacts exist

```sh
COMPOSER_HOME=/private/tmp/strands-runtime-spike-20261020/composer-home COMPOSER_CACHE_DIR=/private/tmp/strands-runtime-spike-20261020/composer-cache composer --working-dir=/private/tmp/strands-runtime-spike-20261020 install --no-interaction --no-progress
python3 /private/tmp/strands-runtime-spike-20261020/run.py
```

All seven proof cases passed. Before committing runtime integration, move its required deterministic acceptance coverage into repository tests rather than depending on these temporary scripts.

## Decision enabled

Use Amp/Revolt tasks, bounded queues and tracked cancellation/shutdown for real bidi concurrency; use WebSockets for OpenAI/Gemini and streamed HTTP/2 for Nova. Keep existing Guzzle/PSR abstractions for ordinary HTTP. Adapt blocking workloads deliberately; a worker boundary must define serialization, captured/shared state, policy callbacks and cancellation rather than silently changing their semantics.

This removes the old transport-feasibility blocker. It does not complete the bidi or background-task port, nor resolve audio hardware/native-processing support.
