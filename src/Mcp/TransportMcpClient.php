<?php

declare(strict_types=1);

namespace Strands\Mcp;

use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\Future;
use Strands\Messages\TextBlock;
use Strands\Runtime\CancellationBridge;
use Strands\Runtime\StopAll;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\TraceContextPropagator;
use Strands\Types\PaginatedList;

use function Amp\async;
use function Amp\delay;

final class TransportMcpClient implements McpTaskClient
{
    use McpV2TaskMethods;
    use McpConnectionRecovery;

    /**
     * The finalized SEP-2663 tasks extension identifier.
     *
     * MCP 1.x advertises the legacy task capability under `tasks`; the 2026-07-28
     * spec advertises finalized support through the extension registry instead.
     */
    public const TASKS_EXTENSION = 'io.modelcontextprotocol/tasks';

    /** Round cap for SEP-2322 input-required retries. */
    public const INPUT_REQUIRED_MAX_ROUNDS = McpClientConfig::DEFAULT_INPUT_REQUIRED_MAX_ROUNDS;

    /** Verbatim upstream cancellation wording for a locally cancelled call. */
    public const CANCELLED_MESSAGE =
        "Tool execution cancelled locally; remote execution may have continued";

    /** Verbatim upstream reason sent with notifications/cancelled. */
    public const CANCELLED_REASON = "Strands agent invocation cancelled";

    private ?McpInitializeResult $initializeResult = null;

    /** @var Future<McpInitializeResult>|null */
    private ?Future $initialization = null;
    /** @var \Fiber<mixed, mixed, mixed, mixed>|null */
    private ?\Fiber $initializationFiber = null;
    private ?DeferredCancellation $disconnection = null;
    private ?\Throwable $connectionFailure = null;
    private ?McpToolListSubscription $toolListSubscription = null;
    private int $connectionGeneration = 0;
    private bool $closing = false;

    /** @var array<string, string> */
    private array $toolTaskSupport = [];

    private bool $closed = false;

    private bool $legacySession = false;

    /** @var list<McpTool>|null */
    private ?array $loadedTools = null;
    private int $toolListRevision = 0;

    /** @var array<string, \Closure(list<McpTool>): void> */
    private array $toolListListeners = [];

    /** @var array<string, McpProgressHandler> */
    private array $progressHandlers = [];

    private ?int $toolsRefreshGeneration = null;
    private bool $toolsRefreshPending = false;
    private bool $notificationDrainScheduled = false;

    private bool $taskProgressWarned = false;

    /** @var array<string, McpTool> */
    private array $toolDefinitions = [];

    public function __construct(
        private McpTransport $transport,
        public McpClientConfig $config = new McpClientConfig(),
        private McpTaskRuntime $taskRuntime = new McpSystemTaskRuntime(),
    ) {
        $this->updateNotificationListener();
    }

    public function __destruct()
    {
        $this->stopToolListSubscription();
    }

    public function start(): self
    {
        $this->initialize();

        return $this;
    }

    public function initialize(): McpInitializeResult
    {
        return $this->initializeSession();
    }

    public function connect(bool $reconnect = false, ?McpCancellationToken $cancellation = null): void
    {
        if ($cancellation?->isCancelled()) {
            throw new McpRequestCancelledException('The MCP connection wait was cancelled.');
        }
        $hasConnectionAttempt = $this->initializeResult !== null || $this->initialization !== null
            || $this->connectionFailure !== null || $this->recovery !== null;
        if ($reconnect && $hasConnectionAttempt) {
            $this->close();
        }
        try {
            if ($this->recovery !== null) {
                $this->waitForRecovery($this->recovery, $cancellation);
            }
            $this->initializeSession(cancellation: $cancellation);
        } catch (McpTaskCancelledException $error) {
            throw new McpRequestCancelledException('The MCP connection wait was cancelled.', previous: $error);
        } catch (McpRequestCancelledException $error) {
            throw $error;
        } catch (\Throwable $error) {
            if (!$this->config->continueOnError || $this->connectionFailure === null) {
                throw $error;
            }
        }
    }

    public function connectionFailed(): bool
    {
        return $this->connectionFailure !== null;
    }

    private function initializeSession(?float $deadline = null, ?McpCancellationToken $cancellation = null): McpInitializeResult
    {
        $this->assertTaskActive(new McpTaskRequestOptions(cancellation: $cancellation));
        if ($this->initializeResult instanceof McpInitializeResult) {
            return $this->initializeResult;
        }
        if ($this->closing) {
            throw new McpConnectionException('The MCP client is disconnecting.');
        }
        if ($this->connectionFailure !== null) {
            throw new McpConnectionException('MCP server failed to connect. Call connect(true) to retry.', previous: $this->connectionFailure);
        }
        if ($this->initializationFiber !== null && $this->initializationFiber === \Fiber::getCurrent()) {
            throw new McpConnectionException('The MCP handshake cannot issue a nested connection request.');
        }
        $this->closed = false;
        $generation = $this->connectionGeneration;
        $disconnection = $this->disconnection ??= new DeferredCancellation();
        $limit = $deadline === null ? $this->config->startupTimeoutSeconds * 1_000 : $this->taskRemaining($deadline);
        $waitingDeadline = new McpResponseDeadline(new McpRequestOptions($limit, cancellation: $cancellation));
        $wait = new CompositeCancellation($disconnection->getCancellation(), $waitingDeadline->cancellation());
        try {
            if ($this->initialization === null) {
                $context = CurrentContext::current();
                $this->initialization = async(fn (): McpInitializeResult => CurrentContext::run(
                    $context,
                    fn (): McpInitializeResult => $this->initializeTransport($generation, $deadline),
                ))->ignore();
            }
            $result = $this->initialization->await($wait);
            $wait->throwIfRequested();
            $this->assertTaskActive(new McpTaskRequestOptions(cancellation: $cancellation));
            return $result;
        } catch (CancelledException $error) {
            if (!$wait->isRequested()) {
                throw $error;
            }
            $this->assertConnectionGeneration($generation);
            $this->assertTaskActive(new McpTaskRequestOptions(cancellation: $cancellation));
            if ($deadline === null) {
                throw new McpConnectionException('Timed out waiting for MCP initialization.', previous: $error);
            }
            throw new McpTaskTimeoutException('MCP task negotiation deadline exceeded.', previous: $error);
        } finally {
            $waitingDeadline->close();
        }
    }

    private function initializeTransport(int $generation, ?float $deadline): McpInitializeResult
    {
        $started = hrtime(true);
        try {
            $this->assertConnectionGeneration($generation);
            $this->initializationFiber = \Fiber::getCurrent();
            $negotiated = $this->negotiateSession($generation, $deadline);
            $this->assertConnectionGeneration($generation);
            if ($this->transport instanceof McpElicitationTransport) {
                $this->transport->setElicitationHandler($negotiated['legacy'] ? $this->config->elicitationHandler : null);
            }
            if ($negotiated['legacy'] && $this->transport instanceof McpNotificationTransport) {
                $this->transport->notify('notifications/initialized');
            }
            $this->assertConnectionGeneration($generation);
            if ($deadline !== null) {
                $this->taskRemaining($deadline);
            }
            if (
                !$negotiated['legacy'] && $negotiated['result']->protocolVersion === McpClientConfig::MODERN_PROTOCOL_VERSION
                && $this->observesToolList() && $this->transport instanceof McpRequestOptionsTransport
            ) {
                $startupRemaining = $this->config->startupTimeoutSeconds * 1_000 - (int) ceil((hrtime(true) - $started) / 1e6);
                if ($startupRemaining <= 0) {
                    throw new McpConnectionException('Timed out opening the tools list-changed subscription.');
                }
                $timeout = $deadline === null ? $startupRemaining : min($startupRemaining, $this->taskRemaining($deadline));
                $this->openToolListSubscription($this->transport, $timeout, $generation);
            }
            $this->assertConnectionGeneration($generation);
            $this->legacySession = $negotiated['legacy'];
            $result = $this->initializeResult = $negotiated['result'];
            $this->dispatchEvent('mcp.client.initialized', result: $result->toArray());
            $this->assertConnectionGeneration($generation);
            $this->listenForLegacyToolChanges();
            $this->handleServerNotifications();
            return $result;
        } catch (\Throwable $error) {
            if ($generation === $this->connectionGeneration) {
                $this->initializeResult = null;
                $this->stopToolListSubscription();
                if ($this->config->continueOnError) {
                    $this->connectionFailure = $error;
                }
                if ($this->transport instanceof McpClosableTransport) {
                    try {
                        $this->transport->close();
                    } catch (\Throwable) {
                        // Keep the original negotiation error.
                    }
                }
            }
            throw $error;
        } finally {
            if ($generation === $this->connectionGeneration) {
                $this->initialization = null;
                $this->initializationFiber = null;
            }
        }
    }

    private function openToolListSubscription(McpRequestOptionsTransport $transport, int $timeout, int $generation): void
    {
        $owner = \WeakReference::create($this);
        $subscription = $this->toolListSubscription = new McpToolListSubscription(
            static function (array $params) use ($owner, $generation): void {
                $client = $owner->get();
                if ($client === null || $client->connectionGeneration !== $generation) {
                    return;
                }
                $client->initializeSession();
                $client->assertConnectionGeneration($generation);
                $client->dispatchEvent('mcp.server.notification', McpToolListSubscription::CHANGED, $params);
                $client->handleServerNotification(McpToolListSubscription::CHANGED, $params);
            },
        );
        $params = ['notifications' => ['toolsListChanged' => true], '_meta' => $this->modernMetadata()];
        $options = new McpRequestOptions($timeout, cancellation: $subscription->cancellation, toolListSubscription: $subscription);
        async(static function () use ($transport, $subscription, $params, $options): void {
            try {
                $transport->requestWithOptions(McpToolListSubscription::METHOD, $params, $options);
                $subscription->finish();
            } catch (\Throwable $error) {
                $subscription->finish($error);
            }
        })->ignore();
        $subscription->awaitReady();
    }

    private function stopToolListSubscription(): void
    {
        $this->toolListSubscription?->cancellation->cancel();
        $this->toolListSubscription = null;
    }

    private function assertConnectionGeneration(int $generation): void
    {
        if ($generation !== $this->connectionGeneration) {
            throw new McpConnectionException('The MCP client was disconnected.');
        }
    }

    /**
     * Probe `server/discover` (SEP-2575), falling back to the legacy
     * `initialize` handshake for pre-2026 servers.
     * @return array{result: McpInitializeResult, legacy: bool}
     */
    private function negotiateSession(int $generation, ?float $deadline): array
    {
        if ($this->config->useServerDiscovery && !$this->transport instanceof SseMcpTransport) {
            try {
                $discovered = $this->initializationRequest('server/discover', [], $deadline);
                $versions = $discovered['supportedVersions'] ?? ($discovered['protocolVersions'] ?? []);
                if (is_array($versions) && in_array(McpClientConfig::MODERN_PROTOCOL_VERSION, $versions, true)) {
                    $discovered['protocolVersion'] = McpClientConfig::MODERN_PROTOCOL_VERSION;
                }
                if ($versions === [] || ($discovered['protocolVersion'] ?? null) === McpClientConfig::MODERN_PROTOCOL_VERSION) {
                    return ['result' => McpInitializeResult::fromArray($discovered), 'legacy' => false];
                }
            } catch (McpProtocolException $exception) {
                $supportsLegacy = $exception->jsonRpcCode === -32022 && is_array($exception->data)
                    && in_array($this->config->protocolVersion, (array) ($exception->data['supported'] ?? []), true);
                if (!$supportsLegacy && !in_array($exception->jsonRpcCode, [-32601, -32000], true)) {
                    throw $exception;
                }
            } catch (McpConnectionException $exception) {
                $this->assertConnectionGeneration($generation);
                // Legacy stdio servers may exit instead of answering an unknown
                // probe. Discard the dead process and pipes before initializing.
                if (!$this->transport instanceof StdioMcpTransport) {
                    throw $exception;
                }

                $this->transport->close();
            }
        }

        return [
            'result' => McpInitializeResult::fromArray($this->initializationRequest('initialize', $this->config->initializeParams(), $deadline)),
            'legacy' => true,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function initializationRequest(string $method, array $params, ?float $deadline): array
    {
        if ($deadline === null) {
            return $this->request($method, $params);
        }
        $timeout = min($this->taskRemaining($deadline), $this->config->taskExecution->requestTimeoutMilliseconds ?? PHP_INT_MAX);
        try {
            $result = $this->request($method, $params, new McpRequestOptions($timeout));
        } catch (\Throwable $exception) {
            if ($this->taskRuntime->now() >= $deadline) {
                throw new McpTaskTimeoutException('MCP task negotiation deadline exceeded.', previous: $exception);
            }
            throw $exception;
        }
        $this->taskRemaining($deadline);
        return $result;
    }

    public function close(): void
    {
        $this->abortRecovery();
        $this->resetConnection();
    }

    private function resetConnection(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->closing = true;
        $this->connectionGeneration++;
        $this->stopToolListSubscription();
        $this->disconnection?->cancel();
        $this->disconnection = null;
        $this->initialization = null;
        $this->initializationFiber = null;
        $this->initializeResult = null;
        $this->connectionFailure = null;
        $this->legacySession = false;
        $this->toolTaskSupport = [];
        $this->toolDefinitions = [];
        $this->loadedTools = null;
        $this->toolListRevision++;
        $this->notificationDrainScheduled = false;
        $this->toolsRefreshGeneration = null;
        $this->toolsRefreshPending = false;
        $this->progressHandlers = [];
        try {
            StopAll::run([
                fn () => $this->dispatchEvent('mcp.client.closing'),
                fn () => $this->transport instanceof McpClosableTransport ? $this->transport->close() : null,
                fn () => $this->dispatchEvent('mcp.client.closed'),
            ]);
        } finally {
            $this->closing = false;
        }
    }

    public function disconnect(): void
    {
        $this->close();
        if (!$this->closing) {
            $this->closed = false;
        }
    }

    public function isInitialized(): bool
    {
        return $this->initializeResult instanceof McpInitializeResult;
    }

    public function initializeResult(): ?McpInitializeResult
    {
        return $this->initializeResult;
    }

    public function serverInstructions(): ?string
    {
        return $this->initializeResult?->instructions;
    }

    /** @return array<string, mixed> */
    public function serverCapabilities(): array
    {
        return $this->initializeResult === null ? [] : $this->initializeResult->capabilities;
    }

    /** @return array<string, mixed> */
    public function serverInfo(): array
    {
        return $this->initializeResult === null ? [] : $this->initializeResult->serverInfo;
    }

    /** @return list<McpTool> */
    public function listTools(?McpToolFilter $filter = null): array
    {
        $revision = $this->toolListRevision;
        $tools = [];
        $paginationToken = null;
        $pageCount = 0;
        do {
            $this->assertListPageAvailable($pageCount++);
            $page = $this->listToolsPage($paginationToken, $filter);
            foreach ($page->all() as $tool) {
                $tools[] = $tool;
            }

            $paginationToken = $page->paginationToken();
        } while ($paginationToken !== null);

        if ($revision === $this->toolListRevision) {
            $this->loadedTools = $tools;
        }

        return $tools;
    }

    /**
     * The tool list cached by the most recent {@see self::listTools()} call.
     *
     * @return list<McpTool>
     */
    public function cachedTools(): array
    {
        return $this->loadedTools ?? [];
    }

    /**
     * @internal
     * @param \Closure(list<McpTool>): void $listener
     */
    public function attachToolConsumer(string $consumerId, \Closure $listener): void
    {
        $this->toolListListeners[$consumerId] = $listener;
        $this->updateNotificationListener();
        $this->listenForLegacyToolChanges();
    }

    /** @internal */
    public function detachToolConsumer(string $consumerId): void
    {
        if (!isset($this->toolListListeners[$consumerId])) {
            return;
        }
        unset($this->toolListListeners[$consumerId]);
        if ($this->toolListListeners === []) {
            $this->updateNotificationListener();
            $this->close();
        }
    }

    private function observesToolList(): bool
    {
        return $this->config->onToolsChanged !== null || $this->toolListListeners !== [];
    }

    private function updateNotificationListener(): void
    {
        if (!$this->transport instanceof McpNotificationListenerTransport) {
            return;
        }
        if (!$this->observesToolList()) {
            $this->transport->setNotificationListener(null);
            return;
        }
        $owner = \WeakReference::create($this);
        $this->transport->setNotificationListener(static function () use ($owner): void {
            $owner->get()?->scheduleNotificationDrain();
        });
    }

    private function listenForLegacyToolChanges(): void
    {
        if (
            $this->legacySession && $this->observesToolList()
            && ($this->serverCapabilities()['tools']['listChanged'] ?? false) === true
            && $this->transport instanceof HttpMcpTransport
        ) {
            $this->transport->listenForNotifications();
        }
    }

    /**
     * Re-list every tool page after a list-changed notification and invoke the
     * registered tools-changed handler with the previous and refreshed names.
     *
     * @return list<McpTool>
     */
    public function refreshTools(): array
    {
        $generation = $this->connectionGeneration;
        $previousNames = array_map(
            static fn(McpTool $tool): string => $tool->name,
            $this->cachedTools(),
        );
        $refreshed = $this->listTools();
        $this->assertConnectionGeneration($generation);
        $this->loadedTools = $refreshed;
        $this->toolListRevision++;
        $this->dispatchEvent(
            "mcp.tools.refreshed",
            result: ["previousNames" => $previousNames, "tools" => $refreshed],
        );

        foreach ($this->toolListListeners as $listener) {
            $this->assertConnectionGeneration($generation);
            $listener($refreshed);
        }
        $this->config->onToolsChanged?->handle($previousNames, $refreshed);

        return $refreshed;
    }

    /** @return PaginatedList<McpTool> */
    public function listToolsPage(
        ?string $paginationToken = null,
        ?McpToolFilter $filter = null,
    ): PaginatedList {
        $response = $this->request(
            "tools/list",
            $this->paginationParams($paginationToken),
        );
        $toolsData = $response["tools"] ?? [];
        if (!is_array($toolsData)) {
            throw new \UnexpectedValueException(
                "MCP tools/list response must include a tools array.",
            );
        }

        $tools = [];
        $effectiveFilter = $filter ?? $this->config->toolFilter;
        foreach ($toolsData as $toolData) {
            if (!is_array($toolData)) {
                throw new \UnexpectedValueException(
                    "MCP tools/list entries must be arrays.",
                );
            }

            /** @var array<string, mixed> $toolData */
            $tool = McpTool::fromArray($toolData);
            $this->cacheToolTaskSupport($tool);
            if ($effectiveFilter === null || $effectiveFilter->allows($tool)) {
                $tools[] = $tool;
            }
        }

        return new PaginatedList($tools, $this->paginationToken($response));
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $meta
     */
    public function callTool(
        string $name,
        array $arguments,
        ?array $meta = null,
        ?McpCancellationToken $cancellation = null,
        ?McpProgressHandler $progress = null,
    ): McpToolResult {
        if ($name === "") {
            throw new \InvalidArgumentException(
                "MCP tool name must not be empty.",
            );
        }

        $meta ??= $this->config->meta;

        // A pre-set token cancels before the MCP request starts.
        if ($cancellation !== null && $cancellation->isCancelled()) {
            return $this->cancelledResult();
        }

        $taskConfig = $this->config->taskExecution;
        if ($taskConfig !== null) {
            $deadline = $this->taskRuntime->now() + $taskConfig->pollTimeoutSeconds;
            try {
                $this->initializeSession($deadline, $cancellation);
                $this->assertTaskActive(new McpTaskRequestOptions(cancellation: $cancellation));
                $this->taskRemaining($deadline);
            } catch (McpTaskCancelledException) {
                return $this->cancelledResult();
            } catch (\Throwable $exception) {
                if ($this->taskRuntime->now() < $deadline) {
                    throw $exception;
                }
                return McpToolResult::text(sprintf('Task <pending> timed out after %d seconds', $taskConfig->pollTimeoutSeconds), true);
            }
            if ($this->supportsV2Tasks()) {
                if (!$this->taskProgressWarned && ($progress ?? $this->config->progressHandler) !== null) {
                    $this->taskProgressWarned = true;
                    error_log('MCP progress callbacks are not delivered for task-routed tool calls.');
                }
                return (new McpTaskRunner($this, $this->taskRuntime))->call($name, $arguments, $meta, $cancellation, $deadline);
            }
        }

        if ($this->shouldUseTask($name)) {
            return $this->callToolAsTask($name, $arguments, $meta, $cancellation);
        }

        $meta = $this->effectiveToolMeta($meta);
        $effectiveProgress = $progress ?? $this->config->progressHandler;
        $token = $effectiveProgress !== null || $this->config->resetTimeoutOnProgress ? $this->nextProgressToken() : null;
        if ($effectiveProgress !== null && $token !== null) {
            $this->progressHandlers[$token] = $effectiveProgress;
        }
        $maxTotal = $this->config->maxTotalRequestSeconds;
        $options = new McpRequestOptions(
            $this->config->requestTimeoutSeconds * 1_000,
            resetTimeoutOnProgress: $this->config->resetTimeoutOnProgress,
            maxTotalTimeoutMilliseconds: $maxTotal === null ? null : $maxTotal * 1_000,
            cancellation: $cancellation,
            onProgress: $effectiveProgress === null ? null : function (array $params) use ($effectiveProgress): void {
                $this->dispatchEvent('mcp.server.notification', 'notifications/progress', $params);
                $this->deliverProgress($effectiveProgress, McpProgress::fromArray($params));
            },
        );

        try {
            $result = McpToolResult::fromArray(
                $this->driveInputRequired(
                    fn (?array $responses, ?string $requestState): array => $this->callToolRound(
                        $name,
                        $arguments,
                        $meta,
                        $responses,
                        $requestState,
                        $token,
                        $options,
                    ),
                    $cancellation,
                ),
            );

            // Cancellation observed while the request was in flight wins over a
            // concurrently arriving result; the remote cancel is best-effort.
            if ($cancellation !== null && $cancellation->isCancelled()) {
                $this->notifyCancelled($name);

                return $this->cancelledResult();
            }

            return $result;
        } catch (McpRequestCancelledException) {
            return $this->cancelledResult();
        } finally {
            if ($token !== null) {
                unset($this->progressHandlers[$token]);
            }
        }
    }

    /**
     * Send one `tools/call` round, carrying input responses and request state.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $meta
     * @param array<string, mixed>|null $inputResponses
     * @return array<string, mixed>
     */
    private function callToolRound(
        string $name,
        array $arguments,
        ?array $meta,
        ?array $inputResponses,
        ?string $requestState,
        ?string $progressToken,
        McpRequestOptions $options,
    ): array {
        $params = $this->toolCallParams($name, $arguments, $meta);
        if ($progressToken !== null) {
            $params["_meta"] = array_replace(
                $params["_meta"] ?? [],
                ["progressToken" => $progressToken],
            );
        }

        if ($inputResponses !== null) {
            $params["inputResponses"] = $inputResponses;
        }

        if ($requestState !== null) {
            $params["requestState"] = $requestState;
        }

        try {
            $result = $this->requestToolRound($params, $options);
            if (($result['resultType'] ?? null) === 'task') {
                throw new McpProtocolException(-32603, 'MCP task handle returned without a negotiated, enabled task lifecycle.');
            }
            return $result;
        } catch (McpProtocolException $exception) {
            if (
                $exception->jsonRpcCode === -32042 &&
                $this->config->elicitationHandler !== null
            ) {
                return $this->handleElicitation($exception);
            }

            throw $exception;
        }
    }

    /**
     * Retry a request until it stops returning an input-required result.
     *
     * The 2026-07-28 spec (SEP-2322) replaced server-initiated requests with
     * multi round-trip requests: instead of sending `elicitation/create` back to
     * the client mid-call, the server returns an input-required result from
     * `tools/call`, `prompts/get`, or `resources/read`, and the client resolves
     * the embedded input requests and retries the call carrying the responses
     * and the echoed opaque request state.
     *
     * @param callable(array<string, mixed>|null, string|null): array<string, mixed> $callOnce
     * @return array<string, mixed>
     */
    private function driveInputRequired(callable $callOnce, ?McpCancellationToken $cancellation = null): array
    {
        $result = $callOnce(null, null);
        for ($round = 0; $round < $this->config->inputRequiredMaxRounds; $round++) {
            if (!$this->isInputRequired($result)) {
                return $result;
            }

            $responses = [];
            foreach ($this->inputRequests($result) as $key => $request) {
                $responses[$key] = $this->resolveInputRequest($request);
            }

            if ($responses === []) {
                $this->pausePolling(50, $cancellation);
            }
            if ($cancellation?->isCancelled()) {
                throw new McpRequestCancelledException(self::CANCELLED_MESSAGE);
            }

            $result = $callOnce(
                $responses === [] ? null : $responses,
                $this->requestState($result),
            );
        }

        if ($this->isInputRequired($result)) {
            throw new McpInputRequiredRoundsExceededException(
                $this->config->inputRequiredMaxRounds,
            );
        }

        return $result;
    }

    private function pausePolling(int $milliseconds, ?McpCancellationToken $cancellation): void
    {
        if ($cancellation === null || !$this->taskRuntime instanceof McpSystemTaskRuntime) {
            $this->taskRuntime->sleep($milliseconds);
            return;
        }

        $bridge = new CancellationBridge($cancellation);
        try {
            delay($milliseconds / 1_000, cancellation: $bridge->cancellation());
        } catch (CancelledException $error) {
            throw new McpRequestCancelledException(self::CANCELLED_MESSAGE, previous: $error);
        } finally {
            $bridge->close();
        }
    }

    /** @param array<string, mixed> $result */
    private function isInputRequired(array $result): bool
    {
        // A state-only result (no embedded requests) is still an input-required
        // result: it asks the client to poll, so it must not be mistaken for a
        // terminal response.
        return array_key_exists("inputRequests", $result) ||
            array_key_exists("input_requests", $result) ||
            $this->requestState($result) !== null;
    }

    /** @param array<string, mixed> $result */
    private function requestState(array $result): ?string
    {
        $state = $result["requestState"] ?? ($result["request_state"] ?? null);

        return is_string($state) && $state !== "" ? $state : null;
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, McpElicitationRequest>
     */
    private function inputRequests(array $result): array
    {
        $requests = $result["inputRequests"] ?? ($result["input_requests"] ?? []);
        if (!is_array($requests)) {
            return [];
        }

        $parsed = [];
        foreach ($requests as $key => $request) {
            if (!is_array($request)) {
                continue;
            }

            /** @var array<string, mixed> $request */
            $parsed[(string) $key] = McpElicitationRequest::fromArray($request);
        }

        return $parsed;
    }

    /** @return array<string, mixed> */
    private function resolveInputRequest(McpElicitationRequest $request): array
    {
        $handler = $this->config->elicitationHandler;
        if ($handler === null) {
            throw new McpProtocolException(
                0,
                "MCP server requested additional input but no elicitation handler is configured.",
                $request->toArray(),
            );
        }

        return $handler->handle($request)->toArray();
    }

    private function cancelledResult(): McpToolResult
    {
        return new McpToolResult(
            content: [new TextBlock(self::CANCELLED_MESSAGE)],
            isError: true,
            metadata: ["cancelled" => true],
        );
    }

    private function notifyCancelled(string $name): void
    {
        if (!$this->transport instanceof McpNotificationTransport) {
            return;
        }

        try {
            $this->transport->notify("notifications/cancelled", [
                "reason" => self::CANCELLED_REASON,
            ]);
        } catch (\Throwable $exception) {
            $this->dispatchEvent(
                "mcp.request.failed",
                "notifications/cancelled",
                ["tool" => $name],
                null,
                $exception,
            );
        }
    }

    private function nextProgressToken(): string
    {
        return 'strands-' . bin2hex(random_bytes(8));
    }

    /** @return PaginatedList<McpPrompt> */
    public function listPrompts(?string $paginationToken = null): PaginatedList
    {
        $response = $this->listResponse("prompts/list", "prompts", $paginationToken);
        $promptsData = $response["prompts"] ?? [];
        if (!is_array($promptsData)) {
            throw new \UnexpectedValueException(
                "MCP prompts/list response must include a prompts array.",
            );
        }

        $prompts = [];
        foreach ($promptsData as $promptData) {
            if (!is_array($promptData)) {
                throw new \UnexpectedValueException(
                    "MCP prompts/list entries must be arrays.",
                );
            }

            /** @var array<string, mixed> $promptData */
            $prompts[] = McpPrompt::fromArray($promptData);
        }

        return new PaginatedList($prompts, $this->paginationToken($response));
    }

    /** @param array<string, mixed> $arguments */
    public function getPrompt(
        string $name,
        array $arguments = [],
    ): McpPromptResult {
        if ($name === "") {
            throw new \InvalidArgumentException(
                "MCP prompt name must not be empty.",
            );
        }

        return McpPromptResult::fromArray(
            $this->driveInputRequired(
                fn (?array $responses, ?string $requestState): array => $this->promptRound(
                    $name,
                    $arguments,
                    $responses,
                    $requestState,
                ),
            ),
        );
    }

    /**
     * Send one `prompts/get` round, carrying input responses and request state.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $inputResponses
     * @return array<string, mixed>
     */
    private function promptRound(
        string $name,
        array $arguments,
        ?array $inputResponses,
        ?string $requestState,
    ): array {
        $params = [
            "name" => $name,
            "arguments" => $arguments,
        ];

        if ($inputResponses !== null) {
            $params["inputResponses"] = $inputResponses;
        }

        if ($requestState !== null) {
            $params["requestState"] = $requestState;
        }

        return $this->request("prompts/get", $params);
    }

    /** @param array<string, mixed> $arguments */
    public function callPrompt(
        string $name,
        array $arguments = [],
    ): McpPromptResult {
        return $this->getPrompt($name, $arguments);
    }

    /** @return PaginatedList<McpResource> */
    public function listResources(
        ?string $paginationToken = null,
    ): PaginatedList {
        $response = $this->listResponse("resources/list", "resources", $paginationToken);
        $resourcesData = $response["resources"] ?? [];
        if (!is_array($resourcesData)) {
            throw new \UnexpectedValueException(
                "MCP resources/list response must include a resources array.",
            );
        }

        $resources = [];
        foreach ($resourcesData as $resourceData) {
            if (!is_array($resourceData)) {
                throw new \UnexpectedValueException(
                    "MCP resources/list entries must be arrays.",
                );
            }

            /** @var array<string, mixed> $resourceData */
            $resources[] = McpResource::fromArray($resourceData);
        }

        return new PaginatedList($resources, $this->paginationToken($response));
    }

    public function readResource(string $uri): McpReadResourceResult
    {
        if ($uri === "") {
            throw new \InvalidArgumentException(
                "MCP resource URI must not be empty.",
            );
        }

        return McpReadResourceResult::fromArray(
            $this->driveInputRequired(
                fn (?array $responses, ?string $requestState): array => $this->resourceRound(
                    $uri,
                    $responses,
                    $requestState,
                ),
            ),
        );
    }

    /**
     * Send one `resources/read` round, carrying input responses and request state.
     *
     * @param array<string, mixed>|null $inputResponses
     * @return array<string, mixed>
     */
    private function resourceRound(
        string $uri,
        ?array $inputResponses,
        ?string $requestState,
    ): array {
        $params = ["uri" => $uri];

        if ($inputResponses !== null) {
            $params["inputResponses"] = $inputResponses;
        }

        if ($requestState !== null) {
            $params["requestState"] = $requestState;
        }

        return $this->request("resources/read", $params);
    }

    /** @return PaginatedList<McpResourceTemplate> */
    public function listResourceTemplates(
        ?string $paginationToken = null,
    ): PaginatedList {
        $response = $this->listResponse("resources/templates/list", "resourceTemplates", $paginationToken);
        $templatesData = $response["resourceTemplates"] ?? [];
        if (!is_array($templatesData)) {
            throw new \UnexpectedValueException(
                "MCP resources/templates/list response must include a resourceTemplates array.",
            );
        }

        $templates = [];
        foreach ($templatesData as $templateData) {
            if (!is_array($templateData)) {
                throw new \UnexpectedValueException(
                    "MCP resource template entries must be arrays.",
                );
            }

            /** @var array<string, mixed> $templateData */
            $templates[] = McpResourceTemplate::fromArray($templateData);
        }

        return new PaginatedList($templates, $this->paginationToken($response));
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $meta
     */
    public function callToolAsTask(
        string $name,
        array $arguments,
        ?array $meta = null,
        ?McpCancellationToken $cancellation = null,
    ): McpToolResult {
        $meta = $this->effectiveToolMeta($meta);
        $taskConfig = $this->config->taskExecution;
        if ($taskConfig === null) {
            return McpToolResult::text(
                "MCP task execution is not enabled.",
                true,
            );
        }

        $params = [
            "name" => $name,
            "arguments" => $arguments,
            "ttl" => $taskConfig->ttlMilliseconds,
        ];
        if ($meta !== null) {
            $params["_meta"] = $meta;
        }

        $deadline = $this->taskRuntime->now() + $taskConfig->pollTimeoutSeconds;
        $request = function (string $method, array $input) use ($taskConfig, $cancellation, $deadline): array {
            if ($cancellation?->isCancelled()) {
                throw new McpRequestCancelledException(self::CANCELLED_MESSAGE);
            }
            $timeout = min($this->taskRemaining($deadline), $taskConfig->requestTimeoutMilliseconds);
            $result = $this->request($method, $input, new McpRequestOptions($timeout, cancellation: $cancellation));
            if ($cancellation?->isCancelled()) {
                throw new McpRequestCancelledException(self::CANCELLED_MESSAGE);
            }
            $this->taskRemaining($deadline);

            return $result;
        };
        $taskId = '<pending>';

        try {
            $created = $request($taskConfig->createMethod, $params);
            $taskId = $this->taskIdFromResponse($created);
            $this->dispatchEvent('mcp.task.created', result: $created);
            while (true) {
                $statusResponse = $request($taskConfig->getMethod, ['taskId' => $taskId]);
                $status = $this->taskStatusFromResponse($statusResponse);
                $this->dispatchEvent('mcp.task.status', result: ['taskId' => $taskId, 'status' => $status]);

                if ($status === 'completed') {
                    $result = $this->taskResult($request($taskConfig->resultMethod, ['taskId' => $taskId]));
                    $this->dispatchEvent('mcp.task.completed', result: ['taskId' => $taskId]);

                    return $result;
                }
                if ($status === 'failed') {
                    return McpToolResult::text($this->taskMessageFromResponse($statusResponse, 'Task failed.'), true);
                }
                if ($status === 'cancelled' || $status === 'canceled') {
                    return McpToolResult::text('Task was cancelled.', true);
                }

                $this->pausePolling(min($taskConfig->pollIntervalMilliseconds, $this->taskRemaining($deadline)), $cancellation);
            }
        } catch (McpRequestCancelledException) {
            return $this->cancelledResult();
        } catch (\Throwable $error) {
            if (!$error instanceof McpTaskTimeoutException && $this->taskRuntime->now() < $deadline) {
                throw $error;
            }

            return McpToolResult::text(sprintf('Task %s polling timed out.', $taskId), true);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = [], ?McpRequestOptions $options = null): array
    {
        $negotiating = $method === 'server/discover' || $method === 'initialize';
        if (!$negotiating && $this->initializeResult === null) {
            $this->joinRecovery($options?->cancellation);
        }
        if ($this->closed) {
            throw new \RuntimeException(
                "MCP client is closed. Call initialize() before issuing requests.",
            );
        }

        if (
            !$negotiating && $this->initializeResult === null
            && ($this->transport instanceof HttpMcpTransport || $this->transport instanceof StdioMcpTransport
                || $this->initialization !== null || $this->connectionFailure !== null)
        ) {
            try {
                $this->initializeSession(cancellation: $options?->cancellation);
            } catch (McpTaskCancelledException $error) {
                throw new McpRequestCancelledException('The MCP request was cancelled before dispatch.', previous: $error);
            }
        }
        $generation = $this->connectionGeneration;
        $modern = $method === 'server/discover' || (
            !$this->legacySession && $this->initializeResult?->protocolVersion === McpClientConfig::MODERN_PROTOCOL_VERSION
        );
        if ($modern) {
            $params['_meta'] = array_replace(
                is_array($params['_meta'] ?? null) ? $params['_meta'] : [],
                $this->modernMetadata(),
            );
        }

        $this->dispatchEvent("mcp.request.started", $method, $params);
        $startedAt = hrtime(true);
        try {
            $this->assertConnectionGeneration($generation);
            $result = $options !== null && $this->transport instanceof McpRequestOptionsTransport
                ? $this->transport->requestWithOptions($method, $params, $options)
                : $this->transport->request($method, $params);
            $this->assertConnectionGeneration($generation);
            $durationMs = (hrtime(true) - $startedAt) / 1_000_000;
            $this->dispatchEvent(
                "mcp.request.completed",
                $method,
                $params,
                $result,
                null,
                $durationMs,
            );
            if (!$negotiating) {
                $this->handleServerNotifications();
            }

            return $result;
        } catch (\Throwable $exception) {
            $durationMs = (hrtime(true) - $startedAt) / 1_000_000;
            $this->dispatchEvent(
                "mcp.request.failed",
                $method,
                $params,
                null,
                $exception,
                $durationMs,
            );

            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function modernMetadata(): array
    {
        $capabilities = $this->config->initializeParams()['capabilities'];
        if ($this->config->taskExecution !== null) {
            $extensions = $capabilities['extensions'] ?? [];
            $extensions = is_array($extensions) ? $extensions : [];
            $extensions[self::TASKS_EXTENSION] = (object) [];
            $capabilities['extensions'] = $extensions;
        }

        return [
            'io.modelcontextprotocol/protocolVersion' => McpClientConfig::MODERN_PROTOCOL_VERSION,
            'io.modelcontextprotocol/clientInfo' => $this->config->clientInfo,
            'io.modelcontextprotocol/clientCapabilities' => (object) $capabilities,
        ];
    }

    /**
     * Drain and dispatch server-pushed notifications.
     *
     * A connection drop surfaces here rather than at the next request: the
     * transport reports it, and callers waiting on the next wake-up see a
     * failure instead of a silently stalled session.
     */
    private function handleServerNotifications(bool $pushed = false): void
    {
        if (!$this->transport instanceof McpServerNotificationTransport) {
            return;
        }

        $toolsChanged = false;
        foreach ($this->transport->drainNotifications() as $notification) {
            $this->dispatchEvent(
                "mcp.server.notification",
                $notification['method'],
                $notification['params'],
            );

            if ($notification['method'] === 'notifications/tools/list_changed') {
                $toolsChanged = true;
                continue;
            }

            $this->handleServerNotification(
                $notification['method'],
                $notification['params'],
            );
        }

        if ($toolsChanged && ($pushed || $this->toolsRefreshGeneration !== $this->connectionGeneration)) {
            $this->handleServerNotification('notifications/tools/list_changed', []);
        }
    }

    private function scheduleNotificationDrain(): void
    {
        if ($this->initializeResult === null || $this->closed || $this->notificationDrainScheduled) {
            return;
        }
        $this->notificationDrainScheduled = true;
        $owner = \WeakReference::create($this);
        $generation = $this->connectionGeneration;
        async(static function () use ($owner, $generation): void {
            $client = $owner->get();
            if ($client !== null && $client->connectionGeneration === $generation) {
                $client->notificationDrainScheduled = false;
                $client->handleServerNotifications(pushed: true);
            }
        })->ignore();
    }

    /** @param array<string, mixed> $params */
    private function handleServerNotification(string $method, array $params): void
    {
        if ($method === "notifications/progress") {
            $this->handleProgress($params);

            return;
        }

        if (
            $method === "notifications/tools/list_changed" &&
            $this->observesToolList()
        ) {
            $this->refreshAfterNotification();
        }
    }

    private function refreshAfterNotification(): void
    {
        $generation = $this->connectionGeneration;
        if ($this->toolsRefreshGeneration === $generation) {
            $this->toolsRefreshPending = true;
            return;
        }
        $this->toolsRefreshGeneration = $generation;
        try {
            do {
                $this->toolsRefreshPending = false;
                try {
                    $this->refreshTools();
                } catch (\Throwable $exception) {
                    if ($this->connectionGeneration === $generation) {
                        $this->dispatchEvent('mcp.request.failed', 'tools/list', exception: $exception);
                    }
                }
            } while ($this->toolsRefreshPending && $this->connectionGeneration === $generation);
        } finally {
            if ($this->toolsRefreshGeneration === $generation) {
                $this->toolsRefreshGeneration = null;
            }
        }
    }

    /** @param array<string, mixed> $params */
    private function handleProgress(array $params): void
    {
        $progress = McpProgress::fromArray($params);
        $handler = $this->progressHandlers[$progress->progressToken] ?? null;
        if ($handler !== null) {
            $this->deliverProgress($handler, $progress);
        }
    }

    private function deliverProgress(McpProgressHandler $handler, McpProgress $progress): void
    {
        try {
            $handler->handle($progress);
        } catch (\Throwable $exception) {
            error_log(sprintf(
                'MCP client <%s> progress callback failed: %s',
                $this->config->serverName,
                $exception->getMessage(),
            ));
        }
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed>|null $result
     */
    private function dispatchEvent(
        string $type,
        ?string $method = null,
        array $params = [],
        ?array $result = null,
        ?\Throwable $exception = null,
        ?float $durationMs = null,
    ): void {
        $this->config->hooks?->dispatch(
            new McpClientEvent(
                $type,
                $this->config->serverName,
                $method,
                $params,
                $result,
                $exception,
                $durationMs,
            ),
        );
    }

    private function assertListPageAvailable(int $pageCount): void
    {
        if ($this->config->listMaxPages !== 0 && $pageCount >= $this->config->listMaxPages) {
            throw new \RuntimeException(sprintf(
                'MCP list exceeded the configured page cap (%d). Use an explicit pagination token or raise listMaxPages.',
                $this->config->listMaxPages,
            ));
        }
    }

    /** @return array<string, mixed> */
    private function listResponse(string $method, string $key, ?string $paginationToken): array
    {
        if ($paginationToken !== null) {
            return $this->request($method, $this->paginationParams($paginationToken));
        }

        $items = [];
        $pageCount = 0;
        do {
            $this->assertListPageAvailable($pageCount++);
            $response = $this->request($method, $this->paginationParams($paginationToken));
            $pageItems = $response[$key] ?? [];
            if (!is_array($pageItems)) {
                throw new \UnexpectedValueException(sprintf('MCP %s response must include a %s array.', $method, $key));
            }

            foreach ($pageItems as $item) {
                $items[] = $item;
            }

            $paginationToken = $this->paginationToken($response);
        } while ($paginationToken !== null);

        return [$key => $items];
    }

    /** @return array<string, mixed> */
    private function paginationParams(?string $paginationToken): array
    {
        return $paginationToken === null ? [] : ["cursor" => $paginationToken];
    }

    /** @param array<string, mixed> $response */
    private function paginationToken(array $response): ?string
    {
        $token =
            $response["nextCursor"] ?? ($response["paginationToken"] ?? null);

        return is_string($token) && $token !== "" ? $token : null;
    }

    /**
     * @param array<string, mixed>|null $meta
     * @return array<string, mixed>|null
     */
    private function effectiveToolMeta(?array $meta): ?array
    {
        $meta ??= $this->config->meta;
        $context = CurrentContext::current();
        if ($context === null) {
            return $meta;
        }
        $meta ??= [];
        foreach (array_keys($meta) as $key) {
            if (in_array(strtolower($key), ['traceparent', 'baggage'], true)) {
                unset($meta[$key]);
            }
        }
        return array_replace($meta, (new TraceContextPropagator())->inject($context));
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $meta
     * @return array<string, mixed>
     */
    private function toolCallParams(
        string $name,
        array $arguments,
        ?array $meta,
    ): array {
        $params = [
            "name" => $name,
            "arguments" => $arguments,
        ];

        if ($meta !== null) {
            $params["_meta"] = $meta;
        }

        return $params;
    }

    private function cacheToolTaskSupport(McpTool $tool): void
    {
        $this->toolDefinitions[$tool->name] = $tool;
        $taskSupport = $tool->execution["taskSupport"] ?? null;
        if (is_string($taskSupport) && $taskSupport !== "") {
            $this->toolTaskSupport[$tool->name] = $taskSupport;
        }
    }

    private function shouldUseTask(string $name): bool
    {
        if (
            $this->config->taskExecution === null ||
            !$this->legacySession ||
            $this->initializeResult?->protocolVersion !== '2025-11-25' ||
            !$this->hasServerTaskSupport()
        ) {
            return false;
        }

        return in_array(
            $this->toolTaskSupport[$name] ?? null,
            ["required", "optional"],
            true,
        );
    }

    private function hasServerTaskSupport(): bool
    {
        $capabilities = $this->serverCapabilities();

        $tasks =
            $capabilities["tasks"] ??
            ($capabilities["experimental"]["tasks"] ?? null);
        if ($tasks === true) {
            return true;
        }

        if (!is_array($tasks)) {
            return false;
        }

        $requests = $tasks["requests"] ?? null;
        if ($requests === true) {
            return true;
        }

        if (!is_array($requests)) {
            return $tasks !== [];
        }

        $tools = $requests["tools"] ?? null;
        if ($tools === true) {
            return true;
        }

        if (!is_array($tools)) {
            return false;
        }

        return ($tools["call"] ?? false) === true;
    }

    /**
     * Check the 2026-07-28 extension registry for finalized tasks support.
     *
     * @param array<string, mixed> $capabilities
     */
    private function advertisesTasksExtension(array $capabilities): bool
    {
        $extensions = $capabilities["extensions"] ?? null;
        if (!is_array($extensions)) {
            return false;
        }

        return isset($extensions[self::TASKS_EXTENSION]) &&
            (is_array($extensions[self::TASKS_EXTENSION]) || $extensions[self::TASKS_EXTENSION] instanceof \stdClass);
    }

    /** @param array<string, mixed> $response */
    private function taskIdFromResponse(array $response): string
    {
        $task = $response["task"] ?? null;
        if (is_array($task)) {
            $taskId = $task["taskId"] ?? ($task["id"] ?? null);
            if (is_string($taskId) && $taskId !== "") {
                return $taskId;
            }
        }

        $taskId = $response["taskId"] ?? ($response["id"] ?? null);
        if (is_string($taskId) && $taskId !== "") {
            return $taskId;
        }

        throw new \UnexpectedValueException(
            "MCP task creation response did not include a task id.",
        );
    }

    /** @param array<string, mixed> $response */
    private function taskStatusFromResponse(array $response): string
    {
        $task = $response["task"] ?? $response;
        if (!is_array($task)) {
            return "unknown";
        }

        $status = $task["status"] ?? null;
        if (is_string($status) && $status !== "") {
            return strtolower($status);
        }

        if (is_array($status)) {
            $state = $status["state"] ?? null;
            if (is_string($state) && $state !== "") {
                return strtolower($state);
            }
        }

        return "unknown";
    }

    /** @param array<string, mixed> $response */
    private function taskMessageFromResponse(
        array $response,
        string $fallback,
    ): string {
        foreach (["statusMessage", "message"] as $key) {
            $value = $response[$key] ?? null;
            if (is_string($value) && $value !== "") {
                return $value;
            }
        }

        $task = $response["task"] ?? null;
        if (is_array($task)) {
            $value = $task["statusMessage"] ?? ($task["message"] ?? null);
            if (is_string($value) && $value !== "") {
                return $value;
            }
        }

        return $fallback;
    }

    /** @param array<string, mixed> $resultResponse */
    private function taskResult(array $resultResponse): McpToolResult
    {
        $result = $resultResponse["result"] ?? $resultResponse;
        if (!is_array($result)) {
            return McpToolResult::text(
                "Task completed but result payload was invalid.",
                true,
            );
        }

        /** @var array<string, mixed> $result */
        return McpToolResult::fromArray($result);
    }

    /**
     * Resolve a `-32042` elicitation error into a tool-result payload.
     *
     * Returned in raw response shape rather than as an `McpToolResult` so the
     * content block's `type` discriminator survives the round trip through
     * {@see McpToolResult::fromArray()}.
     *
     * @return array<string, mixed>
     */
    private function handleElicitation(
        McpProtocolException $exception,
    ): array {
        $handler = $this->config->elicitationHandler;
        if ($handler === null) {
            throw $exception;
        }

        $responses = [];
        foreach ($this->elicitationRequests($exception) as $request) {
            $responses[] = [
                "request" => $request->toArray(),
                "response" => $handler->handle($request)->toArray(),
            ];
        }

        return [
            "content" => [
                [
                    "type" => "text",
                    "text" => "MCP elicitation handled.",
                ],
            ],
            "isError" => true,
            "structuredContent" => ["elicitations" => $responses],
            "metadata" => ["mcpErrorCode" => $exception->jsonRpcCode],
        ];
    }

    /** @return list<McpElicitationRequest> */
    private function elicitationRequests(McpProtocolException $exception): array
    {
        $data = $exception->data;
        if (!is_array($data)) {
            return [
                new McpElicitationRequest(message: $exception->getMessage()),
            ];
        }

        $items =
            $data["elicitations"] ?? (array_is_list($data) ? $data : [$data]);
        if (!is_array($items)) {
            return [McpElicitationRequest::fromArray($data)];
        }

        $requests = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $requests[] = McpElicitationRequest::fromArray($item);
            }
        }

        if ($requests === []) {
            $requests[] = new McpElicitationRequest(
                message: $exception->getMessage(),
            );
        }

        return $requests;
    }
}
