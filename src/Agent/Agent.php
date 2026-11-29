<?php

declare(strict_types=1);

namespace Strands\Agent;

use Amp\Cancellation;
use Amp\CancelledException;
use Generator;
use Strands\BackgroundTasks\BackgroundTasks;
use Strands\BackgroundTasks\BackgroundTasksConfig;
use Strands\BackgroundTasks\InProcessTaskManager;
use Strands\BackgroundTasks\TaskExecution;
use Strands\Conversation\ConversationManager;
use Strands\Conversation\NullConversationManager;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Conversation\SummarizingConversationManager;
use Strands\ContextManager\ContextManager;
use Strands\Exceptions\ConcurrentInvocationException;
use Strands\Experimental\Checkpoint\Checkpoint;
use Strands\Experimental\Checkpoint\CheckpointPosition;
use Strands\Exceptions\ConfigurationException;
use Strands\Exceptions\ContextWindowOverflowException;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\StructuredOutputError;
use Strands\Exceptions\ToolException;
use Strands\Handlers\CallbackHandler;
use Strands\Handlers\NullCallbackHandler;
use Strands\Handlers\PrintingCallbackHandler;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\AfterToolsEvent;
use Strands\Hooks\AgentInitializedEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Hooks\BeforeToolsEvent;
use Strands\Hooks\HookProvider;
use Strands\Hooks\HookRegistry;
use Strands\Hooks\MessageAddedEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Interrupt\InterruptState;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Memory\MemoryManager;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Middleware\AgentStreamContext;
use Strands\Middleware\ExecuteToolContext;
use Strands\Middleware\InvokeModelContext;
use Strands\Middleware\MiddlewareInputPhase;
use Strands\Middleware\MiddlewareOutputPhase;
use Strands\Middleware\MiddlewareRegistry;
use Strands\Middleware\MiddlewareStage;
use Strands\Middleware\MiddlewareStages;
use Strands\Middleware\MiddlewareWrapPhase;
use Strands\Models\BedrockModel;
use Strands\Models\Model;
use Strands\Models\ModelRequest;
use Strands\Models\Routing\ModelRouter;
use Strands\Models\StreamOptions;
use Strands\Models\StreamResult;
use Strands\Models\StructuredOutputRequest;
use Strands\Models\StructuredOutputSchema;
use Strands\Models\StructuredOutputValidationResult;
use Strands\Plugins\PluginRegistry;
use Strands\Runtime\AmpCancellationSignal;
use Strands\Runtime\CancellationBridge;
use Strands\Runtime\CancellationScope;
use Strands\Sandbox\NotASandboxLocalEnvironment;
use Strands\Sandbox\Sandbox;
use Strands\Support\Json;
use Strands\Session\FileSessionManager;
use Strands\Session\IdentifiedSessionManager;
use Strands\Session\LifecycleSessionManager;
use Strands\Session\RepositorySessionManager;
use Strands\Session\S3SessionManager;
use Strands\Session\SessionManager;
use Strands\Types\SnapshotException;
use Strands\Storage\Storage;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\NamespacedStorage;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\EventLoopMetrics;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\Trace;
use Strands\Hooks\AfterEventLoopCycleEvent;
use Strands\Hooks\BeforeEventLoopCycleEvent;
use Strands\Tools\StructuredOutputTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolChoice;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolRegistry;
use Strands\Tools\ToolStreamEvent;

final class Agent implements AgentBase, LocalAgent
{
    /** @var list<Message> */
    private array $messages;

    private ToolRegistry $toolRegistry;

    private ConversationManager $conversationManager;

    private HookRegistry $hooks;

    private CallbackHandler $callbackHandler;

    private ToolExecutor $toolExecutor;

    private PluginRegistry $pluginRegistry;

    private Model $model;
    private ?Model $lastModelCall = null;
    private ?StreamOptions $lastModelCallOptions = null;

    private ?Model $auxModel = null;

    private readonly Sandbox $sandbox;

    private MiddlewareRegistry $middlewareRegistry;

    private EventLoopMetrics $eventLoopMetrics;

    private Storage $storage;


    private int $invocationDepth = 0;

    private InvocationConcurrency $concurrency;

    private bool $cancelled = false;

    private bool $deferredCancel = false;

    private ?string $cancelMessage = null;

    private ?CancellationToken $invocationCancellation = null;

    private bool $invocationCleanupDispatched = false;

    private bool $preservePendingOnCompletion = false;

    private ?StateStore $activeInvocationState = null;

    private ?InvocationContext $activeInvocationContext = null;

    private ?string $modelInvocationId = null;

    /** @var string|list<ContentBlock>|null */
    private string|array|null $systemPrompt;

    private InterruptState $interruptState;

    private ?PendingInvocation $pendingInvocation = null;
    private ?BackgroundTasks $backgroundTasks = null;

    /** @var string|ContentBlock|list<ContentBlock|array<string, mixed>>|array{checkpointResume: array<string, mixed>}|null */
    private string|ContentBlock|array|null $resumeInput = null;

    /** @var list<ContinuationInput> */
    private array $deferredContinuations = [];

    /** @var list<Message>|null */
    private ?array $pendingContinuationMessages = null;

    private ?\Strands\Hooks\AfterInvocationEvent $pendingContinuationEvent = null;

    private bool $structuredOutputActive = false;

    private bool $toolBatchSkipped = false;

    public readonly StateStore $appState;

    public readonly StateStore $modelState;

    private ?MemoryManager $memoryManager;

    private ?ContextManager $contextManager;

    private readonly bool $checkpointing;

    private ?Checkpoint $resumeCheckpoint = null;

    private int $checkpointCycleIndex = 0;

    private ?CheckpointPosition $checkpointResumePosition = null;

    public function __construct(private readonly AgentConfig $config = new AgentConfig())
    {
        $this->concurrency = new InvocationConcurrency($config->concurrentInvocationMode);
        $this->pluginRegistry = new PluginRegistry([...$config->plugins, ...$config->interventions]);
        $this->memoryManager = $config->memoryManager;
        $this->checkpointing = $config->checkpointing;
        if ($this->memoryManager !== null) {
            if ($this->pluginRegistry->has($this->memoryManager->name())) {
                throw new \InvalidArgumentException(
                    "A MemoryManager is already registered via plugins; pass it through the memoryManager parameter instead",
                );
            }
            $this->pluginRegistry->add($this->memoryManager);
        }
        foreach ($config->plugins as $configuredPlugin) {
            if ($configuredPlugin instanceof ContextManager) {
                throw new \InvalidArgumentException(
                    "A ContextManager was passed via plugins; pass it through the contextManager parameter instead so session persistence can detect it",
                );
            }
        }
        $this->contextManager = ContextManager::fromStrategy($config->contextManager);
        if ($this->contextManager !== null) {
            if (
                $config->sessionManager instanceof RepositorySessionManager
                || $config->sessionManager instanceof FileSessionManager
                || $config->sessionManager instanceof S3SessionManager
            ) {
                throw new ConfigurationException('Use SnapshotSessionManager for context management with this session configuration.');
            }
            $this->pluginRegistry->add($this->contextManager);
        }
        $this->setModel($config->model);
        $this->setAuxModel($config->auxModel);
        $this->middlewareRegistry = new MiddlewareRegistry();
        $this->eventLoopMetrics = new EventLoopMetrics();
        $this->messages = array_map($this->withMessageId(...), $config->messages);
        $this->sandbox = $config->sandbox ?? new NotASandboxLocalEnvironment();
        $storage = $config->storage ?? new InMemoryStorage();
        if ($config->sandbox !== null && ($storage instanceof LocalFileStorage || $storage instanceof NamespacedStorage)) {
            $storage = $storage->forSandbox($this->sandbox);
        }
        $this->storage = $storage;
        $this->toolRegistry = new ToolRegistry($config->tools, sortToolSpecs: $config->sortTools);
        foreach ($this->sandbox->getTools() as $sandboxTool) {
            if ($this->toolRegistry->get($sandboxTool->name()) === null) {
                $this->toolRegistry->add($sandboxTool);
            }
        }
        $this->appState = new StateStore($config->appState);
        $this->modelState = new StateStore($config->modelState);
        $this->systemPrompt = $config->systemPrompt;
        if (
            $this->model->isStateful() &&
            ($config->conversationManager !== null || !in_array($config->contextManager, [null, false], true))
        ) {
            throw new ConfigurationException(
                'context_manager and conversation_manager cannot be used with a stateful model.'
                . ' The model manages conversation state server-side.',
            );
        }
        $this->conversationManager = $this->model->isStateful()
            ? new NullConversationManager()
            : ContextManager::resolveConversationManager($config->contextManager, $config->conversationManager);
        $this->hooks = new HookRegistry();
        $this->registerConfiguredHooks($config->hooks);
        if ($this->conversationManager instanceof HookProvider) {
            $this->hooks->addProvider($this->conversationManager);
        }
        if ($config->retryStrategy !== null) {
            $this->hooks->addProvider($config->retryStrategy);
        }
        $this->callbackHandler = $config->callbackHandler ??
            ($config->displayOutput
                ? new PrintingCallbackHandler()
                : new NullCallbackHandler());
        $this->toolExecutor = $config->toolExecutor ?? new ConcurrentToolExecutor();
        $this->interruptState = new InterruptState();

        if ($config->sessionManager instanceof LifecycleSessionManager) {
            $config->sessionManager->initializeSession($this, $config->autoLoadSession, $config->autoSaveSession);
            $this->hooks->addProvider($config->sessionManager);
        }
        if (!$this->pluginRegistry->has('strands:agent-delegation')) {
            $this->pluginRegistry->add(new \Strands\Plugins\AgentDelegation());
        }
        $this->pluginRegistry->initialize($this);
        if ($config->backgroundTasks !== false) {
            $this->backgroundTasks = new BackgroundTasks(
                $this,
                $config->backgroundTasks instanceof BackgroundTasksConfig ? $config->backgroundTasks : new BackgroundTasksConfig(),
            );
        }
        $initializedInterrupts = $this->hooks->dispatch(
            new AgentInitializedEvent($this),
        );
        $this->assertNoUnexpectedInterrupts(
            $initializedInterrupts,
            'agentInitialized',
        );
        $this->autoRestoreSession();
    }

    public function model(): Model
    {
        return $this->model;
    }

    /** @internal */
    public function lastModelCallOptions(): ?StreamOptions
    {
        return $this->lastModelCall === $this->model ? $this->lastModelCallOptions : null;
    }

    public function setModel(Model|string $model): void
    {
        $this->model = $this->pluginRegistry->decorateModel(self::resolveModel($model));
    }

    /**
     * Resolved auxiliary model, falling back to the current main model.
     * Extraction captures it on attachment; other auxiliary consumers resolve it per call.
     */
    public function auxModel(): Model
    {
        return $this->auxModel ?? $this->model;
    }

    /** Null reverts to following the main model. Routers require the main agent loop. */
    public function setAuxModel(Model|string|null $model): void
    {
        if ($model instanceof ModelRouter) {
            throw new \InvalidArgumentException('auxModel must be a Model or a Bedrock model id, not a ModelRouter');
        }
        $this->auxModel = $model === null ? null : self::resolveModel($model);
    }

    /** The configured environment or this agent's stable host default (no isolation). */
    public function sandbox(): Sandbox
    {
        return $this->sandbox;
    }

    /** @internal */
    public function callbackHandler(): CallbackHandler
    {
        return $this->callbackHandler;
    }

    /**
     * Register a stage handler (Wrap by default), or an Input/Wrap/Output phase handler.
     *
     * Input handlers return a context. Output handlers return MiddlewareResult.
     * Wrap handlers yield events and return the stage result, normally with
     * `return yield from $next($context)`. PHP results are generator returns, not yielded events.
     */
    public function addMiddleware(
        MiddlewareStage|MiddlewareInputPhase|MiddlewareWrapPhase|MiddlewareOutputPhase $stageOrPhase,
        callable $handler,
    ): void {
        $this->middlewareRegistry->addMiddleware($stageOrPhase, $handler);
    }

    /**
     * The middleware registry backing the invokeModel, executeTool, and agentStream stages.
     *
     * Internal surface for SDK components: upstream components reach into
     * ``agent._middleware_registry`` directly, so plugins and vended integrations register
     * their handlers here instead of declaring middleware as an agent constructor parameter.
     */
    public function middlewareRegistry(): MiddlewareRegistry
    {
        return $this->middlewareRegistry;
    }

    public function concurrentInvocationMode(): ConcurrentInvocationMode
    {
        return $this->concurrency->mode();
    }

    public function memoryManager(): ?MemoryManager
    {
        return $this->memoryManager;
    }

    public function contextManager(): ?ContextManager
    {
        return $this->contextManager;
    }

    public function shutdown(): void
    {
        try {
            $this->backgroundTasks?->manager->close();
        } finally {
            $this->memoryManager?->flush();
        }
    }

    /** Release the agent's tool providers and their shared connections. */
    public function cleanup(): void
    {
        $this->toolRegistry->cleanup();
    }

    public function backgroundTaskManager(): ?InProcessTaskManager
    {
        return $this->backgroundTasks?->manager;
    }

    /** @internal */
    public function backgroundTaskToolName(): ?string
    {
        return $this->backgroundTasks?->config->manageToolName;
    }

    public function storage(): Storage
    {
        return $this->storage;
    }

    public function sessionManager(): ?SessionManager
    {
        return $this->config->sessionManager;
    }

    public function sessionId(): ?string
    {
        if ($this->config->sessionId !== null) {
            return $this->config->sessionId;
        }
        $manager = $this->config->sessionManager;
        if ($manager instanceof IdentifiedSessionManager && $manager->sessionId() !== null) {
            return $manager->sessionId();
        }

        return $manager !== null ? $this->id() : null;
    }

    public function name(): string
    {
        return $this->config->name;
    }

    public function id(): string
    {
        return $this->config->id;
    }

    public function description(): ?string
    {
        return $this->config->description;
    }

    /** @return string|list<ContentBlock>|null */
    public function systemPrompt(): string|array|null
    {
        return $this->systemPrompt;
    }

    /** @return list<ContentBlock>|null */
    public function systemPromptContent(): ?array
    {
        return is_string($this->systemPrompt) ? [new TextBlock($this->systemPrompt)] : $this->systemPrompt;
    }

    /** @param string|list<ContentBlock>|null $systemPrompt */
    public function setSystemPrompt(string|array|null $systemPrompt): void
    {
        $this->systemPrompt = $systemPrompt;
        $this->autoSyncSession();
    }

    /** @return list<Message> */
    public function messages(): array
    {
        return $this->messages;
    }

    /** @param list<Message> $messages */
    public function setMessages(array $messages): void
    {
        $this->messages = array_map($this->withMessageId(...), array_values($messages));
        $this->autoSyncSession();
    }

    public function toolRegistry(): ToolRegistry
    {
        return $this->toolRegistry;
    }

    /** @return list<string> */
    public function toolNames(): array
    {
        return array_map(static fn (Tool $tool): string => $tool->name(), $this->toolRegistry->all());
    }

    public function hooks(): HookRegistry
    {
        return $this->hooks;
    }

    public function pluginRegistry(): PluginRegistry
    {
        return $this->pluginRegistry;
    }

    public function tools(bool $recordDirectCalls = false): AgentToolProxy
    {
        return new AgentToolProxy($this, $recordDirectCalls);
    }

    public function tool(bool $recordDirectCalls = false): AgentToolProxy
    {
        return $this->tools($recordDirectCalls);
    }

    /**
     * Hooks receive the registered event. A returned Future settles before invocation continues.
     *
     * @return callable(): void
     */
    public function addHook(
        string $eventClass,
        callable $callback,
        int $order = \Strands\Hooks\HookOrder::DEFAULT,
    ): callable {
        return $this->hooks->add($eventClass, $callback, $order);
    }

    public function addHookProvider(HookProvider $provider): void
    {
        $this->hooks->addProvider($provider);
    }

    /** @param array<int|string, mixed> $configuredHooks */
    private function registerConfiguredHooks(array $configuredHooks): void
    {
        foreach ($configuredHooks as $eventClass => $configuredHook) {
            if ($configuredHook instanceof HookProvider) {
                $this->hooks->addProvider($configuredHook);
                continue;
            }

            if (!is_string($eventClass)) {
                throw new \InvalidArgumentException(
                    "Configured hook callbacks must be keyed by event class.",
                );
            }

            if (is_callable($configuredHook)) {
                $this->hooks->add($eventClass, $configuredHook);
                continue;
            }

            if (is_array($configuredHook)) {
                foreach ($configuredHook as $callback) {
                    if (!is_callable($callback)) {
                        throw new \InvalidArgumentException(
                            "Configured hook entries must be callables.",
                        );
                    }

                    $this->hooks->add($eventClass, $callback);
                }
                continue;
            }

            throw new \InvalidArgumentException(
                "Configured hooks must be hook providers, callables, or callable lists.",
            );
        }
    }

    public function isInterrupted(): bool
    {
        return $this->interruptState->isActivated();
    }

    /** @internal Discard the continuation of a child after its orchestrator fails. */
    public function discardPendingInterrupts(): void
    {
        if (!$this->isInvoking()) {
            $this->interruptState->clear();
            $this->pendingInvocation = null;
        }
    }

    /** @internal */
    public function isInvoking(): bool
    {
        return $this->invocationDepth > 0;
    }

    /** @return list<Interrupt> */
    public function interrupts(): array
    {
        return $this->interruptState->all();
    }

    public function eventLoopMetrics(): EventLoopMetrics
    {
        return $this->eventLoopMetrics;
    }

    /** @param string|ContentBlock|list<ContentBlock|array<string, mixed>>|array{checkpointResume: array<string, mixed>} $input */
    public function invoke(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): AgentResult {
        return $this->finishSyncCall(function () use ($input, $options): AgentResult {
            $stream = $this->stream($input, $options);
            foreach ($stream as $_) {
            }

            return $stream->getReturn();
        });
    }

    /**
     * Generate structured data from the current history and an optional temporary prompt.
     *
     * @deprecated Use InvokeOptions::structuredOutputSchema for an agent turn.
     * @param string|array<string, mixed>|StructuredOutputRequest $schema
     * @param string|ContentBlock|Message|array<mixed>|null $prompt
     */
    #[\Deprecated(message: 'Use InvokeOptions::structuredOutputSchema for an agent turn.')]
    public function structuredOutput(array|string|StructuredOutputRequest $schema, string|ContentBlock|Message|array|null $prompt = null): mixed
    {
        if ($this->interruptState->isActivated()) {
            throw new ConfigurationException('Structured output is unavailable while the agent is waiting for interrupt responses.');
        }

        $system = $this->legacyStructuredOutputPrompt();
        $this->openInvocation(null);
        $frame = $this->enterInvocation();
        $state = new StateStore();
        $error = null;
        $this->activeInvocationState = $state;
        $this->activeInvocationContext = null;
        $this->initializeCancellation(null);

        try {
            $input = $prompt === null || $prompt === '' || $prompt === [] ? [] : Continuation::normalize($prompt);
            $before = new BeforeInvocationEvent($this, $state, $input);
            $this->assertNoUnexpectedInterrupts($this->hooks->dispatch($before), 'structured output');
            if ($before->cancel !== false) {
                throw new StructuredOutputError(is_string($before->cancel) ? $before->cancel : 'Structured output was cancelled by a hook.');
            }
            $messages = [...$this->messages, ...($before->messages ?? [])];
            if ($messages === []) {
                throw new \InvalidArgumentException('No conversation history or prompt provided.');
            }
            $request = $schema instanceof StructuredOutputRequest ? $schema : StructuredOutputSchema::from($schema);
            return $this->runStructuredOutput($request ?? throw new \InvalidArgumentException('A schema is required.'), $messages, $system);
        } catch (\Throwable $exception) {
            $error = $exception;
            throw $exception;
        } finally {
            try {
                $last = $this->messages[count($this->messages) - 1] ?? $this->emptyAssistantMessage();
                $after = new AfterInvocationEvent($this, $last, invocationState: $state, error: $error);
                try {
                    $this->assertNoUnexpectedInterrupts($this->hooks->dispatch($after), 'structured output cleanup');
                } finally {
                    Continuation::abandon($after, $error ?? new \LogicException('Direct structured output does not continue the conversation.'));
                }
            } finally {
                $this->leaveInvocation($frame);
            }
        }
    }

    private function legacyStructuredOutputPrompt(): ?string
    {
        if (!is_array($this->systemPrompt)) {
            return $this->systemPrompt;
        }
        $text = [];
        $dropped = [];
        foreach ($this->systemPrompt as $block) {
            if ($block instanceof TextBlock) {
                $text[] = $block->text;
            } else {
                $dropped[$block->type()] = true;
            }
        }
        if ($dropped !== []) {
            $types = array_keys($dropped);
            sort($types);
            trigger_error('Agent::structuredOutput drops system prompt blocks ' . implode(', ', $types) . '. Use InvokeOptions::structuredOutputSchema to retain them.', E_USER_WARNING);
        }

        return $text === [] ? null : implode("\n\n", $text);
    }

    /** @param list<Message> $messages */
    private function runStructuredOutput(StructuredOutputRequest $request, array $messages, ?string $system): mixed
    {
        $telemetry = Telemetry::current();
        $span = $telemetry->config->enabled ? $telemetry->startSpan('execute_structured_output', [
            'gen_ai.system' => 'strands-agents',
            'gen_ai.agent.name' => $this->name(),
            'gen_ai.agent.id' => $this->id(),
            'gen_ai.operation.name' => 'execute_structured_output',
            'gen_ai.input.messages' => $telemetry->config->redact('gen_ai.input.messages', Json::encode($messages)),
            'gen_ai.system_instructions' => $system === null ? null : $telemetry->config->redact('gen_ai.system_instructions', $system),
        ]) : null;
        $scope = $span?->activate();
        try {
            $stream = $this->model->structuredOutput($request, $messages, new StreamOptions(
                systemPrompt: $system,
                cancellationSignal: $this->currentCancellationSignal(),
            ));
            foreach ($stream as $event) {
                $this->emit($event);
            }

            return $stream->getReturn();
        } catch (\Throwable $error) {
            $span?->recordException($error);
            throw $error;
        } finally {
            $scope?->detach();
            $span?->end();
        }
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>>|array{checkpointResume: array<string, mixed>} $input
     * @return Generator<int, object, mixed, AgentResult>
     */
    public function stream(
        string|ContentBlock|array $input,
        ?InvokeOptions $options = null,
    ): Generator {
        return CurrentContext::isolateStream($this->streamInvocation($input, $options));
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>>|array{checkpointResume: array<string, mixed>} $input
     * @return Generator<int, object, mixed, AgentResult>
     */
    private function streamInvocation(
        string|ContentBlock|array $input,
        ?InvokeOptions $options,
    ): Generator {
        if ($this->interruptState->isActivated()) {
            throw new ConfigurationException(
                'Agent is waiting for interrupt responses. Call resume() to continue.',
            );
        }

        $begin = $this->openInvocation($options?->idempotencyToken);
        if ($begin->waitingOn instanceof InflightInvocation) {
            return $this->replayInvocation($begin->waitingOn);
        }

        $frame = $this->enterInvocation();
        $error = null;
        $result = null;

        try {
            $invocationState = new StateStore($options !== null ? $options->invocationState : []);
            $this->activeInvocationState = $invocationState;
            $this->activeInvocationContext = InvocationContext::resolve($options?->limits, $options?->invocationContext);
            $this->initializeCancellation($options?->cancellationSignal);
            $this->eventLoopMetrics->resetUsageMetrics();
            $currentInput = $input;

            $continuationMessages = null;
            while (true) {
                $prompt = $currentInput;
                $invocation = $this->runFreshInvocation(
                    $prompt,
                    $options,
                    $invocationState,
                    continuationMessages: $continuationMessages,
                );
                foreach ($invocation as $event) {
                    yield $this->emit($event);
                }

                $result = $this->completeInvocationPass($invocation->getReturn(), $invocationState);
                if ($this->pendingContinuationMessages !== null) {
                    $continuationMessages = $this->pendingContinuationMessages;
                    $this->pendingContinuationMessages = null;
                    $currentInput = $this->resumeInput ?? '';
                    $this->resumeInput = null;
                    continue;
                }
                if ($this->resumeInput === null) {
                    return $result;
                }

                $currentInput = $this->resumeInput;
                $this->resumeInput = null;
                // Hook resume input remains visible to middleware, but uses continuation append semantics.
                $continuationMessages = [];
            }
        } catch (\Throwable $exception) {
            $error = $exception;
        } finally {
            try {
                if (!$this->invocationCleanupDispatched) {
                    $this->invocationCleanupDispatched = true;
                    $event = new AfterInvocationEvent(
                        $this,
                        $this->messages[count($this->messages) - 1] ?? $this->emptyAssistantMessage(),
                        invocationState: $this->activeInvocationState,
                        error: $error,
                    );
                    $interrupts = $this->hooks->dispatch($event);
                    $this->assertNoUnexpectedInterrupts($interrupts, 'afterInvocation');
                    Continuation::abandon(
                        $event,
                        new \RuntimeException(
                            'Agent stream closed before continuation input was incorporated into agent history',
                        ),
                    );
                }
            } finally {
                $this->concurrency->complete(
                    $begin->registeredToken,
                    $error === null ? $result : null,
                    $error,
                );
                $this->leaveInvocation($frame);
            }
        }

        throw $error;
    }

    /**
     * @param array<string, mixed>|list<array{interruptId: string, response: mixed}> $responses
     * @param list<Tool|callable|AgentBase|iterable<mixed>>|null $tools Runtime invocation overrides for a restored turn.
     */
    public function resume(
        array $responses,
        ?CancellationSignal $cancellationSignal = null,
        ?InvocationContext $invocationContext = null,
        ?array $tools = null,
    ): AgentResult {
        return $this->finishSyncCall(function () use ($responses, $cancellationSignal, $invocationContext, $tools): AgentResult {
            $stream = $this->streamResume($responses, $cancellationSignal, $invocationContext, $tools);
            foreach ($stream as $_) {
            }

            return $stream->getReturn();
        });
    }

    /**
     * @param callable(): AgentResult $call
     */
    private function finishSyncCall(callable $call): AgentResult
    {
        try {
            return $call();
        } finally {
            $this->memoryManager?->flush();
            foreach ($this->pluginRegistry->all() as $plugin) {
                if ($plugin instanceof MemoryManager && $plugin !== $this->memoryManager) {
                    $plugin->awaitScheduledExtraction();
                }
            }
        }
    }

    /**
     * @param array<string, mixed>|list<array{interruptId: string, response: mixed}> $responses
     * @param list<Tool|callable|AgentBase|iterable<mixed>>|null $tools Runtime invocation overrides for a restored turn.
     * @return Generator<int, object, mixed, AgentResult>
     */
    public function streamResume(
        array $responses,
        ?CancellationSignal $cancellationSignal = null,
        ?InvocationContext $invocationContext = null,
        ?array $tools = null,
    ): Generator {
        return CurrentContext::isolateStream($this->streamResumption($responses, $cancellationSignal, $invocationContext, $tools));
    }

    /**
     * @param array<string, mixed>|list<array{interruptId: string, response: mixed}> $responses
     * @param list<Tool|callable|AgentBase|iterable<mixed>>|null $tools
     * @return Generator<int, object, mixed, AgentResult>
     */
    private function streamResumption(
        array $responses,
        ?CancellationSignal $cancellationSignal,
        ?InvocationContext $invocationContext,
        ?array $tools,
    ): Generator {
        if (!$this->interruptState->isActivated()) {
            throw new ConfigurationException('Agent is not waiting for interrupt responses.');
        }
        if (!$this->pendingInvocation instanceof PendingInvocation) {
            throw new ConfigurationException('This snapshot does not contain a portable interrupted invocation.');
        }

        $pendingInvocation = $this->pendingInvocation->bindRuntimeTools($tools);
        $begin = $this->openInvocation($pendingInvocation->options?->idempotencyToken);
        if ($begin->waitingOn instanceof InflightInvocation) {
            return $this->replayInvocation($begin->waitingOn);
        }

        $frame = $this->enterInvocation();
        $error = null;
        $result = null;

        try {
            $this->initializeCancellation($cancellationSignal ?? $pendingInvocation->options?->cancellationSignal);
            $invocationState = new StateStore($pendingInvocation->invocationState);
            $this->activeInvocationState = $invocationState;
            $this->activeInvocationContext = $invocationContext ?? $pendingInvocation->invocationContext
                ?? InvocationContext::resolve(
                    $pendingInvocation->options?->limits,
                    $pendingInvocation->options?->invocationContext,
                );
            $this->interruptState->resume($responses);
            $this->eventLoopMetrics->resetUsageMetrics();
            yield $this->emit(
                new AgentEvent(
                    'interruptResumed',
                    array_map(
                        static fn (Interrupt $interrupt): array => $interrupt->toArray(),
                        $this->interruptState->all(),
                    ),
                ),
            );

            $invocation = $this->resumePendingInvocation($pendingInvocation, $invocationState);
            foreach ($invocation as $event) {
                yield $this->emit($event);
            }

            $result = $this->completeInvocationPass($invocation->getReturn(), $invocationState);
            while ($this->pendingContinuationMessages !== null || $this->resumeInput !== null) {
                $continuationMessages = $this->pendingContinuationMessages ?? [];
                $this->pendingContinuationMessages = null;
                $currentInput = $this->resumeInput ?? '';
                $this->resumeInput = null;
                $prompt = $currentInput;
                $freshInvocation = $this->runFreshInvocation(
                    $prompt,
                    null,
                    $invocationState,
                    continuationMessages: $continuationMessages,
                );
                foreach ($freshInvocation as $event) {
                    yield $this->emit($event);
                }
                $result = $this->completeInvocationPass($freshInvocation->getReturn(), $invocationState);
            }

            return $result;
        } catch (\Throwable $exception) {
            $error = $exception;
        } finally {
            try {
                if (!$this->invocationCleanupDispatched) {
                    $this->invocationCleanupDispatched = true;
                    $event = new AfterInvocationEvent(
                        $this,
                        $this->messages[count($this->messages) - 1] ?? $this->emptyAssistantMessage(),
                        invocationState: $this->activeInvocationState,
                        error: $error,
                    );
                    $interrupts = $this->hooks->dispatch($event);
                    $this->assertNoUnexpectedInterrupts($interrupts, 'afterInvocation');
                    Continuation::abandon(
                        $event,
                        new \RuntimeException(
                            'Agent stream closed before continuation input was incorporated into agent history',
                        ),
                    );
                }
            } finally {
                $this->concurrency->complete(
                    $begin->registeredToken,
                    $error === null ? $result : null,
                    $error,
                );
                $this->leaveInvocation($frame);
            }
        }

        throw $error;
    }

    private function emit(object $event): object
    {
        ($this->callbackHandler)($event);

        return $event;
    }

    /**
     * @param list<Message> $messages
     */
    private function projectedInputTokens(array $messages, StreamOptions $options): ?int
    {
        try {
            return ModelRequest::countTokens($this->model, $messages, $options);
        } catch (\Throwable) {
            return null;
        }
    }

    private function reduceContext(ContextWindowOverflowException $exception): bool
    {
        $manager = $this->conversationManager;
        $reduced = $manager instanceof SummarizingConversationManager
            ? $manager->reduceContext($this->messages, $exception, $this->activeInvocationContext, $this->auxModel(), $this->currentCancellationSignal())
            : $manager->reduceContext($this->messages, $exception);
        if ($reduced === $this->messages) {
            return false;
        }

        $this->messages = $reduced;

        return true;
    }

    /**
     * @param list<Message> $messages
     * @return Generator<int, object, mixed, StreamResult>
     */
    private function streamModelCall(Model $model, array $messages, StreamOptions $options): Generator
    {
        $options = $this->contextManager?->callTools($this, $model, $options, record: true) ?? $options;
        $this->lastModelCall = $model;
        $this->lastModelCallOptions = new StreamOptions(
            systemPrompt: $options->systemPrompt,
            toolSpecs: $options->toolSpecs,
            deferredTools: $options->deferredTools,
        );
        $dynamicTrailingBlocks = $options->dynamicTrailingBlocks;
        $messages = ModelRequest::prepare($model, $messages, $dynamicTrailingBlocks);
        if ($dynamicTrailingBlocks !== $options->dynamicTrailingBlocks) {
            $options = $options->withDynamicTrailingBlocks($dynamicTrailingBlocks);
        }
        $result = yield from (new CancellationAwareModelStream($model))->streamAggregated(
            $messages,
            $options,
        );
        if ($result->metadata?->usage !== null) {
            $usage = $result->metadata->usage;
            $this->activeInvocationContext?->recordUsage($usage, $model->providerName(), $model->modelId());
            $this->eventLoopMetrics->updateUsage($usage);
        }
        if ($result->metadata?->metrics !== null) {
            $this->eventLoopMetrics->updateMetrics($result->metadata->metrics);
        }

        return $result;
    }

    /**
     * Stop at the next safe point, or let the current tool batch finish first.
     * Deferred cancellation does not set the signal and is a no-op on a plain-text turn.
     * Non-null messages replace earlier cancellation messages; null leaves them unchanged.
     * Setting cancelBackgroundTasks also stops outstanding background work. On an idle agent,
     * that setting cancels only background work and leaves the next invocation available.
     */
    public function cancel(
        ?string $message = null,
        bool $afterCurrentTools = false,
        bool $cancelBackgroundTasks = false,
    ): void {
        if (!$cancelBackgroundTasks || $this->isInvoking()) {
            if ($message !== null) {
                $this->cancelMessage = $message;
            }
            if ($afterCurrentTools) {
                $this->deferredCancel = true;
            } else {
                $this->cancelled = true;
                $this->invocationCancellation?->cancel();
            }
        }
        if ($cancelBackgroundTasks) {
            $this->backgroundTasks?->manager->cancelAll();
        }
    }

    private function initializeCancellation(?CancellationSignal $external): void
    {
        $this->invocationCancellation = new CancellationToken($external);
        if ($this->cancelled) {
            $this->invocationCancellation->cancel();
        }
    }

    /** @phpstan-impure */
    public function isCancelled(): bool
    {
        return $this->cancelled || ($this->invocationCancellation?->isCancelled() ?? false);
    }

    public function currentCancellationSignal(): ?CancellationSignal
    {
        return $this->invocationCancellation;
    }

    public function currentInvocationContext(): ?InvocationContext
    {
        return $this->activeInvocationContext;
    }

    /** @param array<string, mixed> $input */
    public function callTool(
        string $name,
        array $input = [],
        bool $record = false,
    ): mixed {
        return DirectToolCalls::value($this, $name, $input, $record);
    }

    /** @param array<string, mixed> $input */
    public function callToolResult(
        string $name,
        array $input = [],
        bool $record = false,
    ): ToolResultBlock {
        return DirectToolCalls::result($this, $name, $input, $record);
    }

    /**
     * @param array<string, mixed> $input
     * @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock>
     */
    public function streamTool(
        string $name,
        array $input = [],
        bool $record = false,
    ): Generator {
        $acquiredLock = false;
        if ($record) {
            $acquiredLock = $this->concurrency->tryAcquireLock();
            if (!$acquiredLock) {
                throw new ConcurrentInvocationException(
                    'Direct tool call cannot be made while the agent is in the middle of an invocation. '
                    . 'Pass record: false to allow direct tool calls during agent invocation.',
                );
            }
        }

        try {
            return yield from DirectToolCalls::stream(
                $this,
                $name,
                $input,
                $this->interruptState,
                $record ? $this->recordDirectToolCall(...) : null,
            );
        } finally {
            if ($acquiredLock) {
                $this->concurrency->releaseLock();
            }
        }
    }

    private function recordDirectToolCall(ToolUseBlock $toolUse, ToolResultBlock $result): void
    {
        $this->messages[] = $this->withMessageId(new Message(Role::Assistant, [$toolUse]));
        $this->messages[] = $this->withMessageId(new Message(Role::User, [$result]));
        $this->autoSyncSession();
    }

    public function takeSnapshot(): Snapshot
    {
        return $this->captureSnapshot(true);
    }

    private function captureSnapshot(bool $includePending = false): Snapshot
    {
        $interruptState = $includePending ? $this->interruptState->toArray() : [];
        if ($includePending && $this->interruptState->isActivated()) {
            $pending = $this->pendingInvocation?->toArray();
            if ($pending !== null) {
                $interruptState['pendingInvocation'] = $pending;
            }
        }

        return new Snapshot(
            messages: $this->messages,
            appState: $this->appState->all(),
            modelState: $this->modelState->all(),
            systemPrompt: $this->systemPrompt,
            conversationManagerClass: $this->conversationManager::class,
            conversationManagerState: $this->conversationManager->exportState(),
            interruptState: $interruptState,
        );
    }

    public function loadSnapshot(Snapshot $snapshot): void
    {
        $snapshot->validate();
        if ($snapshot->scope !== Snapshot::SCOPE_AGENT) {
            throw new SnapshotException('An agent can only restore an agent-scoped snapshot.');
        }
        $fields = $snapshot->fields();
        $restoringBackground = $this->invocationDepth === 0 && in_array(Snapshot::FIELD_STATE, $fields, true);
        if ($restoringBackground && $this->backgroundTasks?->manager->hasLiveTasks() === true) {
            throw new SnapshotException('Settle active background tasks before loading a snapshot.');
        }
        $interruptState = null;
        $pendingInvocation = null;
        if (in_array(Snapshot::FIELD_INTERRUPT_STATE, $fields, true)) {
            $interruptState = InterruptState::fromArray($snapshot->interruptState);
            $pending = $snapshot->interruptState['pendingInvocation'] ?? null;
            if ($interruptState->isActivated() && $pending !== null) {
                if (!is_array($pending)) {
                    throw new SnapshotException('Invalid pending invocation snapshot.');
                }
                $pendingInvocation = PendingInvocation::fromArray($pending);
            }
        }
        if (in_array(Snapshot::FIELD_CONVERSATION_MANAGER_STATE, $fields, true)) {
            if (
                $snapshot->conversationManagerClass !== '' &&
                $snapshot->conversationManagerClass !== $this->conversationManager::class
            ) {
                throw new ConfigurationException(sprintf(
                    'Cannot load snapshot for conversation manager %s into %s.',
                    $snapshot->conversationManagerClass,
                    $this->conversationManager::class,
                ));
            }
            $this->conversationManager->importState($snapshot->conversationManagerState);
        }
        if (in_array(Snapshot::FIELD_MESSAGES, $fields, true)) {
            $this->messages = array_map($this->withMessageId(...), $snapshot->messages);
        }
        if (in_array(Snapshot::FIELD_STATE, $fields, true)) {
            $this->appState->replace($snapshot->appState);
        }
        if (in_array(Snapshot::FIELD_MODEL_STATE, $fields, true)) {
            $this->modelState->replace($snapshot->modelState);
        }
        if (in_array(Snapshot::FIELD_SYSTEM_PROMPT, $fields, true)) {
            $this->systemPrompt = $snapshot->systemPrompt;
        }
        if ($interruptState !== null) {
            $this->interruptState = $interruptState;
            $this->pendingInvocation = $pendingInvocation;
        }
        if ($restoringBackground) {
            $this->backgroundTasks?->restore();
        }
    }

    public function saveSession(?string $snapshotId = null): string
    {
        return $this->requireSessionManager()->save(
            $this->sessionId() ?? $this->id(),
            $this->takeSnapshot(),
            $snapshotId,
        );
    }

    public function syncSession(?string $snapshotId = null): string
    {
        return $this->saveSession(
            $snapshotId ?? $this->config->autoSessionSnapshotId,
        );
    }

    public function loadSession(string $snapshotId): void
    {
        $this->loadSnapshot($this->requireSessionManager()->load($this->sessionId() ?? $this->id(), $snapshotId));
    }

    public function loadLatestSession(): bool
    {
        $sessionManager = $this->requireSessionManager();
        $snapshots = $this->visibleSnapshotIds($sessionManager->list($this->sessionId() ?? $this->id()));
        if ($snapshots === []) {
            return false;
        }

        $this->loadSnapshot($sessionManager->load($this->sessionId() ?? $this->id(), $snapshots[0]));

        return true;
    }

    /** @return list<string> */
    public function listSnapshots(): array
    {
        return array_values($this->visibleSnapshotIds(
            $this->requireSessionManager()->list($this->sessionId() ?? $this->id()),
        ));
    }

    public function deleteSession(): void
    {
        $this->requireSessionManager()->delete($this->sessionId() ?? $this->id());
    }

    public function asTool(
        ?string $name = null,
        ?string $description = null,
        bool $preserveContext = false,
        bool $delegate = false,
    ): \Strands\Tools\AgentTool {
        if (!$preserveContext && $this->config->sessionManager !== null) {
            throw new ConfigurationException(
                'preserveContext=false cannot be used when a session manager is configured.',
            );
        }

        return \Strands\Tools\AgentTool::fromAgent(
            $this,
            $name,
            $description,
            $preserveContext,
            $delegate,
        );
    }

    public function expectsStructuredOutput(): bool
    {
        return $this->structuredOutputActive;
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>>|array{checkpointResume: array<string, mixed>} $input
     * @param list<Message>|null $continuationMessages
     * @param list<Message>|null $passMessages
     * @return Generator<int, object, mixed, AgentResult>
     * @phpstan-impure
     */
    private function runFreshInvocation(
        string|ContentBlock|array $input,
        ?InvokeOptions $options,
        ?StateStore $invocationState = null,
        ?array $continuationMessages = null,
        ?array $passMessages = null,
    ): Generator {
        $this->preservePendingOnCompletion = false;
        $invocationState ??= new StateStore(
            $options !== null ? $options->invocationState : [],
        );
        $this->checkpointCycleIndex = 0;
        $this->checkpointResumePosition = null;
        $this->resumeCheckpoint = null;
        $this->invocationCleanupDispatched = false;
        $this->activeInvocationState = $invocationState;
        $this->modelInvocationId = bin2hex(random_bytes(8));
        $passMessages ??= $continuationMessages !== null && $input === '' ? [] : $this->passMessages($input);
        $beforeInvocation = new BeforeInvocationEvent(
            $this,
            $invocationState,
            $passMessages,
        );
        $interrupts = $this->hooks->dispatch($beforeInvocation);
        if ($interrupts !== []) {
            $this->abandonPendingContinuation();
            $this->registerInterrupts(
                $interrupts,
                new PendingInvocation(
                    stage: 'before_invocation',
                    snapshot: $this->captureSnapshot(),
                    input: $input,
                    options: $options,
                    invocationState: $invocationState->all(),
                    invocationContext: $this->activeInvocationContext,
                ),
            );
            yield $this->interruptEvent();

            return $this->finalizeResult(
                $this->messages[count($this->messages) - 1] ?? $this->emptyAssistantMessage(),
                StopReason::Interrupt,
                $invocationState,
            );
        }

        if ($beforeInvocation->cancel !== false) {
            $this->abandonPendingContinuation();
            $cancelText = is_string($beforeInvocation->cancel)
                ? $beforeInvocation->cancel
                : 'invocation denied by hook';
            $cancelMessage = Message::assistant($cancelText);
            yield $this->appendMessageEvent($cancelMessage, $invocationState);

            return $this->finalizeResult(
                $cancelMessage,
                StopReason::EndTurn,
                $invocationState,
            );
        }

        $continuationEvent = $continuationMessages !== null ? $this->pendingContinuationEvent : null;
        $terminal = function (
            array $messages,
            StateStore $state,
        ) use (
            $input,
            $options,
            $continuationMessages,
            $continuationEvent,
        ): Generator {
            $limit = $this->activeInvocationContext?->reachedLimit();
            if ($limit !== null) {
                return $this->finalizeResult(
                    $this->messages[count($this->messages) - 1] ?? $this->emptyAssistantMessage(),
                    $limit,
                    $state,
                );
            }

            /** @var list<Message> $messages */
            if ($continuationMessages !== null) {
                foreach (
                    $this->appendContinuationMessages(
                        [...$continuationMessages, ...$messages],
                        $state,
                        $continuationEvent,
                    ) as $event
                ) {
                    yield $event;
                }
            } else {
                if (is_array($input) && !array_is_list($input) && !$this->consumeCheckpointResume($input)) {
                    throw new \InvalidArgumentException('checkpoint | missing required key in checkpointResume block');
                }
                foreach ($messages as $message) {
                    yield $this->appendMessageEvent($message, $state);
                }
            }

            return yield from $this->continueModelLoop(
                startIteration: 1,
                options: $options,
                structuredOutputRequest: $this->resolveStructuredOutputRequest($options),
                invocationState: $state,
                lastMessage: $this->messages[count($this->messages) - 1] ?? $this->emptyAssistantMessage(),
                structuredOutput: null,
            );
        };

        try {
            return yield from $this->runPassWithMiddleware(
                $terminal,
                $passMessages,
                $invocationState,
                $passMessages === [] ? [] : $input,
                $options,
                null,
            );
        } finally {
            Continuation::abandon(
                $continuationEvent,
                new \RuntimeException('Continuation was not incorporated into agent history'),
            );
            if ($this->pendingContinuationEvent === $continuationEvent) {
                $this->pendingContinuationEvent = null;
            }
        }
    }

    /**
     * Run one whole invocation pass through the AgentStreamStage middleware chain.
     *
     * The terminal builds the pass from the context it receives, so replacements reach
     * history and the event loop. The chain streams events and returns the pass's
     * {@see AgentResult}. ``$reinterrupts`` is the pending invocation this pass is replaying
     * (null for a fresh pass) and is recorded on any agent-stream interrupt so a later resume
     * can route back to this pass rather than restarting from the caller's input.
     *
     * Without registered handlers this is a pure pass-through, so the middleware-free path
     * stays byte-for-byte identical to the pre-middleware one.
     *
     * @param callable(list<Message>, StateStore): Generator<int, object, mixed, AgentResult> $innerPass
     * @param list<Message> $messages Input for this pass, not history or prepared continuations.
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>>|array{checkpointResume: array<string, mixed>}|null $passInput
     * @return Generator<int, object, mixed, AgentResult>
     * @phpstan-impure
     */
    private function runPassWithMiddleware(
        callable $innerPass,
        array $messages,
        StateStore $invocationState,
        string|ContentBlock|array|null $passInput,
        ?InvokeOptions $passOptions,
        ?PendingInvocation $reinterrupts,
    ): Generator {
        if (!$this->middlewareRegistry->hasHandlers(MiddlewareStages::agentStream())) {
            return yield from $innerPass($messages, $invocationState);
        }

        $passStartSnapshot = $this->captureSnapshot();
        $passProducedResult = false;
        $passCanResumeTools = false;

        // Snapshot the interrupts BEFORE the pass so a gate's re-read after $next survives a
        // tool cycle ending mid-pass and clearing the live map. Empty when not activated, so
        // a dead cycle's retained response cannot resolve a fresh gate.
        $interrupts = [];
        if ($this->interruptState->isActivated()) {
            foreach ($this->interruptState->all() as $interrupt) {
                $interrupts[$interrupt->id] = $interrupt;
            }
        }

        $context = new AgentStreamContext(
            agent: $this,
            messages: $messages,
            invocationState: $invocationState,
            interrupts: $interrupts,
            invocationContext: $this->activeInvocationContext,
        );

        $terminal = function (mixed $context) use ($innerPass, &$passProducedResult, &$passCanResumeTools): Generator {
            if (!$context instanceof AgentStreamContext) {
                throw new \TypeError(sprintf(
                    'AgentStream middleware must pass an AgentStreamContext, got %s.',
                    get_debug_type($context),
                ));
            }

            $this->activeInvocationState = $context->invocationState;
            $result = yield from $innerPass($context->messages, $context->invocationState);
            $passProducedResult = true;
            $passCanResumeTools = $result->stopReason === StopReason::Interrupt
                && $this->pendingInvocation?->stage === 'before_tool_call';

            return $result;
        };

        try {
            $chain = $this->middlewareRegistry->invoke(
                MiddlewareStages::agentStream(),
                $context,
                $terminal,
            );
            // Raw pass-through: stream()/streamResume() own event emission for a pass, so the
            // chain must not emit as well (that would double-fire the callback handler).
            foreach ($chain as $event) {
                yield $event;
            }

            $result = $chain->getReturn();
            if (!$result instanceof AgentResult) {
                throw new \TypeError(sprintf(
                    'AgentStream middleware must return an AgentResult, got %s.',
                    get_debug_type($result),
                ));
            }

            return $result;
        } catch (InterruptException $exception) {
            // Refuse a late interrupt: the pass already produced its assistant turn, so a
            // resume would call the model again and duplicate the turn in history.
            if ($passProducedResult && !$passCanResumeTools) {
                $this->interruptState->clear();

                throw new \RuntimeException(
                    sprintf(
                        'interrupt_name=<%s> | agent-stream middleware interrupted after the pass produced its result | interrupt before the pass produces its assistant turn',
                        $exception->interrupt->name,
                    ),
                    0,
                    $exception,
                );
            }

            $lastMessage = $this->messages[count($this->messages) - 1]
                ?? $this->emptyAssistantMessage();
            $invocationState = $this->activeInvocationState?->all() ?? [];
            if ($passCanResumeTools && $this->pendingInvocation !== null) {
                // Keep the tool-resume route instead of replaying the already-produced model turn.
                $reinterrupts = $this->pendingInvocation;
                $passStartSnapshot = $reinterrupts->snapshot;
                $passInput = null;
            }
            $registered = [];
            if ($this->interruptState->isActivated()) {
                foreach ($this->interruptState->all() as $interrupt) {
                    $registered[$interrupt->id] = $interrupt;
                }
            }
            foreach ($exception->interrupts as $interrupt) {
                $existing = $registered[$interrupt->id] ?? null;
                if ($existing === null || $existing->response !== null) {
                    $registered[$interrupt->id] = $interrupt;
                }
            }
            $this->registerInterrupts(
                array_values($registered),
                new PendingInvocation(
                    stage: 'agent_stream',
                    snapshot: $passStartSnapshot,
                    input: $passInput,
                    options: $passOptions,
                    invocationState: $invocationState,
                    lastMessage: $lastMessage,
                    resumedFrom: $reinterrupts,
                    invocationContext: $this->activeInvocationContext,
                ),
            );
            $unanswered = array_values(array_filter(
                $this->interruptState->all(),
                static fn (Interrupt $interrupt): bool => $interrupt->response === null,
            ));
            yield new AgentEvent('interrupt', array_map(
                static fn (Interrupt $interrupt): array => $interrupt->toArray(),
                $unanswered,
            ));

            return new AgentResult(
                lastMessage: $lastMessage,
                stopReason: StopReason::Interrupt,
                messages: $this->messages,
                invocationState: $invocationState,
                interrupts: $unanswered,
                metrics: $this->eventLoopMetrics,
                invocationContext: $this->activeInvocationContext,
            );
        }
    }

    /** @return Generator<int, object, mixed, AgentResult> */
    private function resumePendingInvocation(
        PendingInvocation $pendingInvocation,
        ?StateStore $invocationState = null,
    ): Generator {
        $interruptState = $this->interruptState;
        $this->loadSnapshot($pendingInvocation->snapshot);
        $this->interruptState = $interruptState;
        $invocationState ??= new StateStore($pendingInvocation->invocationState);
        $this->activeInvocationState = $invocationState;
        $this->preservePendingOnCompletion = false;
        $this->invocationCleanupDispatched = false;

        if ($pendingInvocation->stage === 'before_invocation') {
            return yield from $this->runFreshInvocation(
                $pendingInvocation->input ?? '',
                $pendingInvocation->options,
                $invocationState,
            );
        }
        if ($pendingInvocation->stage === 'agent_stream') {
            return yield from $this->resumeAgentStreamPending($pendingInvocation, $invocationState);
        }

        $terminal = function (array $messages, StateStore $state) use ($pendingInvocation): Generator {
            foreach ($messages as $message) {
                yield $this->appendMessageEvent($message, $state);
            }

            return match ($pendingInvocation->stage) {
                'before_model_call' => yield from $this->continueModelLoop(
                    startIteration: $pendingInvocation->iteration,
                    options: $pendingInvocation->options,
                    structuredOutputRequest: $pendingInvocation->structuredOutputRequest,
                    invocationState: $state,
                    lastMessage: $pendingInvocation->lastMessage ??
                        ($this->messages[count($this->messages) - 1] ?? $this->emptyAssistantMessage()),
                    structuredOutput: $pendingInvocation->structuredOutput,
                    resumingTurn: true,
                    structuredOutputRetry: $pendingInvocation->structuredOutputRetry,
                ),
                'before_tool_call' => yield from $this->resumePendingToolCalls($pendingInvocation, $state),
                default => throw new ConfigurationException(sprintf(
                    'Unsupported pending invocation stage "%s".',
                    $pendingInvocation->stage,
                )),
            };
        };

        return yield from $this->runPassWithMiddleware(
            $terminal,
            [],
            $invocationState,
            null,
            $pendingInvocation->options,
            $pendingInvocation,
        );
    }

    /**
     * Replay the pass an agent-stream middleware interrupt halted.
     *
     * An agent-stream interrupt stops a whole pass rather than a point inside it, so resuming
     * re-runs the pass from its start: the invocation it was replaying (``resumedFrom``) when
     * there is one, otherwise the fresh-mode pass rebuilt from ``input``/``options``. Either
     * way the replay is re-wrapped in the agentStream stage so the gate that raised the
     * interrupt runs again — this time resolving its answered response — before the pass.
     *
     * @return Generator<int, object, mixed, AgentResult>
     * @phpstan-impure
     */
    private function resumeAgentStreamPending(
        PendingInvocation $pendingInvocation,
        ?StateStore $invocationState = null,
    ): Generator {
        $invocationState ??= new StateStore($pendingInvocation->invocationState);
        $original = $pendingInvocation->resumedFrom;
        if ($original instanceof PendingInvocation) {
            return yield from $this->resumePendingInvocation($original, $invocationState);
        }

        if ($pendingInvocation->input !== null) {
            return yield from $this->runFreshInvocation(
                $pendingInvocation->input,
                $pendingInvocation->options,
                $invocationState,
                passMessages: $pendingInvocation->input === [] ? [] : null,
            );
        }

        throw new ConfigurationException(
            sprintf(
                'Unsupported pending invocation stage "%s".',
                $pendingInvocation->stage,
            ),
        );
    }

    /** @return Generator<int, object, mixed, AgentResult> */
    private function resumePendingToolCalls(
        PendingInvocation $pendingInvocation,
        ?StateStore $invocationState = null,
    ): Generator {
        $assistantMessage = $this->messages[count($this->messages) - 1] ?? null;
        if (!$assistantMessage instanceof Message) {
            throw new ConfigurationException(
                'Cannot resume tool execution without the assistant tool-use message.',
            );
        }

        $invocationState ??= new StateStore($pendingInvocation->invocationState);
        $registry = $this->buildInvocationToolRegistry(
            $pendingInvocation->options,
            $pendingInvocation->structuredOutputRequest,
        );

        $toolResults = yield from $this->executeToolUses(
            assistantMessage: $assistantMessage,
            toolUses: $pendingInvocation->remainingToolUses,
            registry: $registry,
            invocationState: $invocationState,
            options: $pendingInvocation->options,
            structuredOutputRequest: $pendingInvocation->structuredOutputRequest,
            iteration: $pendingInvocation->iteration,
            structuredOutput: $pendingInvocation->structuredOutput,
            toolResults: $pendingInvocation->toolResults,
            structuredOutputRetry: $pendingInvocation->structuredOutputRetry,
        );

        if ($toolResults instanceof AgentResult) {
            return $toolResults;
        }

        if ($this->toolBatchSkipped && $this->isCancelled()) {
            $this->toolBatchSkipped = false;
            $this->pendingInvocation = $pendingInvocation;

            return yield from $this->finishToolCancellation(
                $assistantMessage,
                $invocationState,
                $pendingInvocation->structuredOutput,
                preservePending: true,
            );
        }

        $toolResultMessage = new Message(Role::User, $toolResults);
        yield $this->appendMessageEvent($toolResultMessage, $invocationState);

        $structuredMessage = $pendingInvocation->structuredOutputRequest === null
            ? null
            : $this->structuredOutputMessage($assistantMessage, $toolResults);
        if ($this->deferredCancel || $this->isCancelled()) {
            $structuredOutput = $pendingInvocation->structuredOutput;
            if ($structuredMessage instanceof Message) {
                $parseResult = $this->extractStructuredOutput(
                    $structuredMessage,
                    $pendingInvocation->structuredOutputRequest,
                );
                $structuredOutput = $parseResult->valid ? $parseResult->value : $structuredOutput;
            }

            return yield from $this->finishToolCancellation($assistantMessage, $invocationState, $structuredOutput);
        }
        if ($structuredMessage instanceof Message) {
            yield $this->appendMessageEvent($structuredMessage, $invocationState);
            $parseResult = $this->extractStructuredOutput(
                $structuredMessage,
                $pendingInvocation->structuredOutputRequest,
            );

            return $this->finalizeResult(
                $structuredMessage,
                StopReason::EndTurn,
                $invocationState,
                $parseResult->valid ? $parseResult->value : null,
            );
        }

        $checkpoint = $this->afterToolsCheckpoint();
        if ($checkpoint instanceof Checkpoint) {
            return $this->finalizeResult(
                $toolResultMessage,
                StopReason::Checkpoint,
                $invocationState,
                $pendingInvocation->structuredOutput,
                $checkpoint,
            );
        }

        return yield from $this->continueModelLoop(
            startIteration: $pendingInvocation->iteration + 1,
            options: $pendingInvocation->options,
            structuredOutputRequest: $pendingInvocation->structuredOutputRequest,
            invocationState: $invocationState,
            lastMessage: $toolResultMessage,
            structuredOutput: $pendingInvocation->structuredOutput,
            structuredOutputRetry: $pendingInvocation->structuredOutputRetry,
        );
    }

    /** @return Generator<int, object, mixed, AgentResult> */
    private function continueModelLoop(
        int $startIteration,
        ?InvokeOptions $options,
        ?StructuredOutputRequest $structuredOutputRequest,
        StateStore $invocationState,
        Message $lastMessage,
        mixed $structuredOutput,
        bool $resumingTurn = false,
        bool $structuredOutputRetry = false,
    ): Generator {
        $useNativeStructuredOutput = $this->useNativeStructuredOutput(
            $options,
            $structuredOutputRequest,
        );
        $negotiateStructuredOutput = $useNativeStructuredOutput && $this->model->negotiatesStructuredOutput();
        $this->structuredOutputActive = $structuredOutputRequest !== null && (!$useNativeStructuredOutput || $negotiateStructuredOutput);
        $outputTool = $this->structuredOutputActive ? $structuredOutputRequest : null;
        $fixedRegistry = $options?->tools === null ? null : $this->buildInvocationToolRegistry($options, $outputTool);
        $stopReason = StopReason::EndTurn;
        $this->applyCheckpointResume();

        $maxIterations = $this->config->maxIterations;
        for ($iteration = $startIteration; $maxIterations === null || $iteration <= $maxIterations; $iteration++) {
            if ($this->isCancelled()) {
                $lastMessage = Message::assistant($this->cancelMessage ?? 'Cancelled by user');
                yield $this->appendMessageEvent($lastMessage, $invocationState);
                $stopReason = StopReason::Cancelled;
                break;
            }

            $limitReason = $resumingTurn ? null : $this->activeInvocationContext?->takeTurn();
            $resumingTurn = false;
            if ($limitReason !== null) {
                $stopReason = $limitReason;
                break;
            }

            $registry = $fixedRegistry ?? $this->buildInvocationToolRegistry($options, $outputTool);
            $cycleAttributes = [
                'event_loop_cycle_id' => sprintf(
                    'cycle-%d',
                    $this->eventLoopMetrics->cycleCount + 1,
                ),
            ];
            [, $cycleTrace] = $this->eventLoopMetrics->startCycle(
                $cycleAttributes,
            );
            $this->assertNoUnexpectedInterrupts($this->hooks->dispatch(new BeforeEventLoopCycleEvent(
                $this,
                $cycleTrace->id,
                $this->messages,
            )), 'beforeEventLoopCycle');

            $replayToolUse = $this->checkpointResumePosition === CheckpointPosition::AfterModel
                && $lastMessage->toolUses() !== [];
            $result = new StreamResult($lastMessage, StopReason::ToolUse);
            $modelAttempt = 1;
            $emptyToolUseAttempts = 0;
            while (!$replayToolUse) {
                if ($this->isCancelled()) {
                    $this->endModelCycle($cycleTrace, $cycleAttributes);

                    $lastMessage = Message::assistant($this->cancelMessage ?? 'Cancelled by user');
                    yield $this->appendMessageEvent($lastMessage, $invocationState);

                    return $this->finalizeResult($lastMessage, StopReason::Cancelled, $invocationState, $structuredOutput);
                }
                $messagesForModel = $this->messagesForModel();
                $streamOptions = new StreamOptions(
                    systemPrompt: $this->systemPrompt,
                    sessionId: $this->sessionId(),
                    cancellationSignal: $this->currentCancellationSignal(),
                    toolSpecs: $registry->specs(),
                    toolChoice: $structuredOutputRetry && $this->structuredOutputActive
                        ? ToolChoice::tool(StructuredOutputTool::NAME)
                        : $options?->toolChoice,
                    modelState: $this->modelState,
                    structuredOutput: $useNativeStructuredOutput && (!$negotiateStructuredOutput || $structuredOutputRetry)
                        ? $structuredOutputRequest
                        : null,
                    invocationId: $this->modelInvocationId,
                    invocationContext: $this->activeInvocationContext,
                );
                $projectedRequest = $this->contextManager?->callTools($this, $this->model, $streamOptions) ?? $streamOptions;
                $hasModelMiddleware = $this->middlewareRegistry->hasHandlers(MiddlewareStages::invokeModel());
                if (!$hasModelMiddleware) {
                    $this->model->prepareModelCall($messagesForModel, $projectedRequest);
                }
                $beforeModelCall = new BeforeModelCallEvent(
                    $this,
                    $messagesForModel,
                    $invocationState,
                    $this->model,
                    $this->projectedInputTokens(
                        $messagesForModel,
                        $projectedRequest,
                    ),
                    request: $projectedRequest,
                );
                try {
                    $interrupts = $this->hooks->dispatch($beforeModelCall);
                    $modelContinuation = $this->prepareModelContinuation($beforeModelCall);
                } catch (\Throwable $error) {
                    Continuation::abandon($beforeModelCall, $error);
                    throw $error;
                }
                if ($modelContinuation === null) {
                    Continuation::abandon(
                        $beforeModelCall,
                        new \RuntimeException(
                            'Agent stream closed before continuation input was incorporated into agent history',
                        ),
                    );
                } elseif ($interrupts !== [] || $beforeModelCall->cancel !== false) {
                    Continuation::abandon(
                        $beforeModelCall,
                        new \RuntimeException('Continuation abandoned by BeforeModelCallEvent'),
                    );
                } else {
                    foreach (
                        $this->appendContinuationMessages(
                            $modelContinuation,
                            $invocationState,
                            $beforeModelCall,
                        ) as $continuationEvent
                    ) {
                        yield $continuationEvent;
                    }
                    $messagesForModel = $this->messagesForModel(countModelCall: false);
                    $beforeModelCall->messages = $messagesForModel;
                    $beforeModelCall->projectedInputTokens = $this->projectedInputTokens(
                        $messagesForModel,
                        $projectedRequest,
                    );
                    if (!$hasModelMiddleware) {
                        $this->model->prepareModelCall($messagesForModel, $projectedRequest);
                    }
                    $lastMessage = $messagesForModel[count($messagesForModel) - 1] ?? $lastMessage;
                }
                $dynamicTrailingBlocks = max(
                    $beforeModelCall->dynamicTrailingBlocks,
                    $this->dynamicTrailingBlockCount($messagesForModel, $beforeModelCall->messages),
                );
                if ($dynamicTrailingBlocks > 0) {
                    $streamOptions = new StreamOptions(
                        systemPrompt: $streamOptions->systemPrompt,
                        toolSpecs: $streamOptions->toolSpecs,
                        toolChoice: $streamOptions->toolChoice,
                        modelState: $streamOptions->modelState,
                        structuredOutput: $streamOptions->structuredOutput,
                        sessionId: $streamOptions->sessionId,
                        dynamicTrailingBlocks: $dynamicTrailingBlocks,
                        cancellationSignal: $streamOptions->cancellationSignal,
                        invocationId: $streamOptions->invocationId,
                        invocationContext: $streamOptions->invocationContext,
                    );
                }
                if ($interrupts !== []) {
                    $this->registerInterrupts(
                        $interrupts,
                        new PendingInvocation(
                            stage: 'before_model_call',
                            snapshot: $this->captureSnapshot(),
                            options: $options,
                            invocationState: $invocationState->all(),
                            iteration: $iteration,
                            structuredOutputRequest: $structuredOutputRequest,
                            lastMessage: $lastMessage,
                            structuredOutput: $structuredOutput,
                            invocationContext: $this->activeInvocationContext,
                            structuredOutputRetry: $structuredOutputRetry,
                        ),
                    );
                    $this->endModelCycle($cycleTrace, $cycleAttributes);
                    yield $this->interruptEvent();

                    return $this->finalizeResult(
                        $lastMessage,
                        StopReason::Interrupt,
                        $invocationState,
                        $structuredOutput,
                    );
                }

                if ($beforeModelCall->cancel !== false) {
                    $cancelText = is_string($beforeModelCall->cancel)
                        ? $beforeModelCall->cancel
                        : 'model call denied by hook';
                    $result = new StreamResult(
                        Message::assistant($cancelText),
                        StopReason::EndTurn,
                    );
                    $afterModelCall = new AfterModelCallEvent(
                        $this,
                        $result->message,
                        $result->stopReason,
                        $invocationState,
                        result: $result,
                        attemptCount: $modelAttempt,
                    );
                    $afterModelInterrupts = $this->hooks->dispatch($afterModelCall);
                    $this->assertNoUnexpectedInterrupts(
                        $afterModelInterrupts,
                        'afterModelCall',
                    );
                    if ($afterModelCall->retry) {
                        $modelAttempt++;
                        continue;
                    }

                    $result = $afterModelCall->result ?? $result;
                    break;
                }

                try {
                    $modelStateSnapshot = new StateStore($this->modelState->all());
                    $aggregator = $hasModelMiddleware
                        ? $this->middlewareRegistry->invoke(
                            MiddlewareStages::invokeModel(),
                            new InvokeModelContext(
                                agent: $this,
                                messages: $beforeModelCall->messages,
                                systemPrompt: $streamOptions->systemPrompt,
                                toolSpecs: $streamOptions->toolSpecs,
                                toolChoice: $streamOptions->toolChoice,
                                invocationState: $invocationState,
                                model: $this->model,
                                projectedInputTokens: $beforeModelCall->projectedInputTokens,
                                dynamicTrailingBlocks: $dynamicTrailingBlocks,
                                structuredOutputRequest: $streamOptions->structuredOutput,
                                invocationContext: $this->activeInvocationContext,
                            ),
                            // With middleware registered, provider preparation and option
                            // materialization move into the terminal so a context transformed by
                            // an input handler reaches the model call.
                            function (mixed $context) use (
                                $streamOptions,
                                $modelStateSnapshot,
                            ): Generator {
                                if (!$context instanceof InvokeModelContext) {
                                    throw new \TypeError(sprintf(
                                        'InvokeModel middleware must pass an InvokeModelContext, got %s.',
                                        get_debug_type($context),
                                    ));
                                }

                                $resolved = new StreamOptions(
                                    systemPrompt: $context->systemPrompt,
                                    sessionId: $streamOptions->sessionId,
                                    cancellationSignal: $streamOptions->cancellationSignal,
                                    toolSpecs: $context->toolSpecs,
                                    toolChoice: $context->toolChoice,
                                    // The isolated snapshot, not the live store: middleware
                                    // mutations of agent.modelState must not reach the call,
                                    // and the write-back below carries the provider's own
                                    // writes back into the live store on success.
                                    modelState: $modelStateSnapshot,
                                    structuredOutput: $context->structuredOutputRequest,
                                    invocationId: $streamOptions->invocationId,
                                    dynamicTrailingBlocks: $context->dynamicTrailingBlocks,
                                    invocationContext: $context->invocationContext,
                                );
                                $context->model->prepareModelCall($context->messages, $resolved);

                                return yield from $this->streamModelCall(
                                    $context->model,
                                    $context->messages,
                                    $resolved,
                                );
                            },
                        )
                        : $this->streamModelCall(
                            $this->model,
                            $beforeModelCall->messages,
                            $streamOptions,
                        );

                    foreach ($aggregator as $event) {
                        yield $event;
                    }

                    $result = $aggregator->getReturn();
                    if ($hasModelMiddleware) {
                        // Written back only on success (an exception never reaches here), so
                        // middleware mutations of the live store cannot leak into the call.
                        $this->modelState->replace($modelStateSnapshot->all());
                    }
                } catch (\Throwable $exception) {
                    $afterModelCall = new AfterModelCallEvent(
                        $this,
                        invocationState: $invocationState,
                        error: $exception,
                        attemptCount: $modelAttempt,
                    );
                    $afterModelInterrupts = $this->hooks->dispatch($afterModelCall);
                    $this->assertNoUnexpectedInterrupts(
                        $afterModelInterrupts,
                        'afterModelCall',
                    );

                    if ($afterModelCall->retry) {
                        $modelAttempt++;
                        continue;
                    }

                    if ($exception instanceof ContextWindowOverflowException) {
                        try {
                            if ($this->reduceContext($exception)) {
                                $modelAttempt++;
                                continue;
                            }
                        } catch (\Throwable $reductionError) {
                            if ($this->isCancelled()) {
                                continue;
                            }
                            $this->endModelCycle($cycleTrace, $cycleAttributes, error: $reductionError);
                            throw $reductionError;
                        }
                    }

                    $this->endModelCycle($cycleTrace, $cycleAttributes, error: $exception);
                    throw $exception;
                }

                $afterModelCall = new AfterModelCallEvent(
                    $this,
                    $result->message,
                    $result->stopReason,
                    $invocationState,
                    attemptCount: $modelAttempt,
                    result: $result,
                );
                $afterModelInterrupts = $this->hooks->dispatch($afterModelCall);
                $this->assertNoUnexpectedInterrupts(
                    $afterModelInterrupts,
                    'afterModelCall',
                );

                if ($afterModelCall->retry) {
                    $modelAttempt++;
                    continue;
                }

                if ($afterModelCall->result instanceof StreamResult) {
                    $result = $afterModelCall->result;
                } elseif ($afterModelCall->message instanceof Message) {
                    $result = new StreamResult(
                        $afterModelCall->message,
                        $afterModelCall->stopReason ?? $result->stopReason,
                        $result->metadata,
                        $result->redaction,
                    );
                }

                if ($result->stopReason === StopReason::ToolUse && $result->message->toolUses() === []) {
                    if (++$emptyToolUseAttempts === 1) {
                        $modelAttempt++;
                        continue;
                    }
                    $error = new ModelException('Model stopped for tool use twice without returning a tool use block.');
                    $this->endModelCycle($cycleTrace, $cycleAttributes, $result->message, error: $error);
                    throw $error;
                }

                break;
            }

            // Hooks retain the real model response. Cancellation text is a new message,
            // never an in-place mutation of a message captured by a hook.
            if ($result->stopReason === StopReason::Cancelled && $this->cancelMessage !== null) {
                $result = new StreamResult(
                    new Message($result->message->role, [new TextBlock($this->cancelMessage)]),
                    $result->stopReason,
                    $result->metadata,
                    $result->redaction,
                );
            }
            $assistantMessage = $result->message;
            $lastMessage = $assistantMessage;
            $stopReason = $result->stopReason;

            if ($result->redaction !== null) {
                $this->redactLastUserMessage($result->redaction['userMessage']);
            }

            if (
                $stopReason !== StopReason::ToolUse ||
                $assistantMessage->toolUses() === []
            ) {
                yield $this->appendMessageEvent($assistantMessage, $invocationState);
                if ($stopReason === StopReason::Cancelled) {
                    $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage);
                    break;
                }
                $firstStructuredTurn = $negotiateStructuredOutput && !$structuredOutputRetry;
                $parseResult = $firstStructuredTurn
                    ? StructuredOutputValidationResult::invalid('The structured output turn is still required.')
                    : $this->extractStructuredOutput($assistantMessage, $structuredOutputRequest);
                if ($parseResult->valid) {
                    $structuredOutput = $parseResult->value;
                } else {
                    if ($structuredOutputRetry || ($useNativeStructuredOutput && !$negotiateStructuredOutput)) {
                        $this->activeInvocationContext?->recordStructuredOutputFailure();
                    }
                    $limitReason = $this->activeInvocationContext?->reachedLimit();
                    if ($limitReason !== null) {
                        $stopReason = $limitReason;
                        $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage);
                        break;
                    }
                    if (!$this->shouldRetryStructuredOutput($structuredOutputRequest, $parseResult, $iteration, $structuredOutputRetry)) {
                        $error = new StructuredOutputError(
                            $parseResult->error ?? 'Structured output did not match the schema.',
                        );
                        $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage, error: $error);
                        throw $error;
                    }
                    $retryMessage = $firstStructuredTurn && $structuredOutputRequest !== null
                        ? Message::user($structuredOutputRequest->prompt)
                        : $this->structuredOutputRetryMessage($structuredOutputRequest, $parseResult);
                    yield $this->appendMessageEvent($retryMessage, $invocationState);
                    $lastMessage = $retryMessage;
                    $structuredOutputRetry = true;
                    $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage);
                    continue;
                }
                $lastMessage = $assistantMessage;
                $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage);
                break;
            }

            if (!$replayToolUse) {
                if ($structuredOutputRetry && !$useNativeStructuredOutput && $this->structuredOutputToolIds($assistantMessage) === []) {
                    $this->activeInvocationContext?->recordStructuredOutputFailure();
                }
                yield $this->appendMessageEvent($assistantMessage, $invocationState);
                $assistantMessage = $this->messages[count($this->messages) - 1];
                $lastMessage = $assistantMessage;
            }

            $afterModelCheckpoint = $this->afterModelCheckpoint();
            if ($afterModelCheckpoint instanceof Checkpoint) {
                $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage);

                return $this->finalizeResult(
                    $assistantMessage,
                    StopReason::Checkpoint,
                    $invocationState,
                    $structuredOutput,
                    $afterModelCheckpoint,
                );
            }

            $toolResults = yield from $this->executeToolUses(
                assistantMessage: $assistantMessage,
                toolUses: $assistantMessage->toolUses(),
                registry: $registry,
                invocationState: $invocationState,
                options: $options,
                structuredOutputRequest: $structuredOutputRequest,
                iteration: $iteration,
                structuredOutput: $structuredOutput,
                structuredOutputRetry: $structuredOutputRetry,
            );

            if ($toolResults instanceof AgentResult) {
                $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage);

                return $toolResults;
            }

            $toolResultMessage = new Message(Role::User, $toolResults);
            yield $this->appendMessageEvent($toolResultMessage, $invocationState);
            $lastMessage = $toolResultMessage;

            $structuredMessage = $structuredOutputRequest === null
                ? null
                : $this->structuredOutputMessage($assistantMessage, $toolResults);
            if ($this->deferredCancel || $this->isCancelled()) {
                if ($structuredMessage instanceof Message) {
                    $parseResult = $this->extractStructuredOutput($structuredMessage, $structuredOutputRequest);
                    $structuredOutput = $parseResult->valid ? $parseResult->value : $structuredOutput;
                }
                $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage, $toolResultMessage);

                return yield from $this->finishToolCancellation($assistantMessage, $invocationState, $structuredOutput);
            }
            if ($structuredMessage instanceof Message) {
                yield $this->appendMessageEvent($structuredMessage, $invocationState);
                $lastMessage = $structuredMessage;
                $stopReason = StopReason::EndTurn;
                $parseResult = $this->extractStructuredOutput(
                    $structuredMessage,
                    $structuredOutputRequest,
                );
                if ($parseResult->valid) {
                    $structuredOutput = $parseResult->value;
                } elseif ($this->shouldRetryStructuredOutput($structuredOutputRequest, $parseResult, $iteration, $structuredOutputRetry)) {
                    $retryMessage = $this->structuredOutputRetryMessage(
                        $structuredOutputRequest,
                        $parseResult,
                    );
                    yield $this->appendMessageEvent($retryMessage, $invocationState);
                    $lastMessage = $retryMessage;
                    $structuredOutputRetry = true;
                    $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage, $toolResultMessage);
                    continue;
                }
                if (!$parseResult->valid) {
                    $error = new StructuredOutputError(
                        $parseResult->error ?? "Structured output did not match the schema.",
                    );
                    $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage, $toolResultMessage, $error);
                    throw $error;
                }
                $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage, $toolResultMessage);
                break;
            }

            $afterToolsCheckpoint = $this->afterToolsCheckpoint();
            $this->endModelCycle($cycleTrace, $cycleAttributes, $assistantMessage, $toolResultMessage);
            if ($afterToolsCheckpoint instanceof Checkpoint) {
                return $this->finalizeResult(
                    $lastMessage,
                    StopReason::Checkpoint,
                    $invocationState,
                    $structuredOutput,
                    $afterToolsCheckpoint,
                );
            }
        }

        return $this->finalizeResult(
            $lastMessage,
            $stopReason,
            $invocationState,
            $structuredOutput,
        );
    }

    /** @param array<string, bool|int|float|string|null> $attributes */
    private function endModelCycle(
        Trace $trace,
        array $attributes,
        ?Message $message = null,
        ?Message $toolResult = null,
        ?\Throwable $error = null,
    ): void {
        $this->eventLoopMetrics->endCycle($trace->startTime, $trace, $attributes);
        $this->assertNoUnexpectedInterrupts(
            $this->hooks->dispatch(new AfterEventLoopCycleEvent($this, $trace->id, $message, $toolResult, $error)),
            'afterEventLoopCycle',
        );
    }

    /**
     * @param list<ToolUseBlock> $toolUses
     * @param list<ToolResultBlock> $toolResults
     * @return Generator<int, object, mixed, list<ToolResultBlock>|AgentResult>
     */
    private function executeToolUses(
        Message $assistantMessage,
        array $toolUses,
        ToolRegistry $registry,
        StateStore $invocationState,
        ?InvokeOptions $options,
        ?StructuredOutputRequest $structuredOutputRequest,
        int $iteration,
        mixed $structuredOutput,
        array $toolResults = [],
        bool $structuredOutputRetry = false,
    ): Generator {
        $this->toolBatchSkipped = false;

        $beforeTools = new BeforeToolsEvent($this, $assistantMessage, $invocationState);
        $interrupts = $this->hooks->dispatch($beforeTools);
        if ($interrupts !== []) {
            $this->registerInterrupts($interrupts, new PendingInvocation(
                stage: 'before_tool_call',
                snapshot: $this->captureSnapshot(),
                options: $options,
                invocationState: $invocationState->all(),
                iteration: $iteration,
                structuredOutputRequest: $structuredOutputRequest,
                lastMessage: $assistantMessage,
                structuredOutput: $structuredOutput,
                toolResults: $toolResults,
                remainingToolUses: $toolUses,
                invocationContext: $this->activeInvocationContext,
                structuredOutputRetry: $structuredOutputRetry,
            ));
            yield $this->interruptEvent();

            return $this->finalizeResult($assistantMessage, StopReason::Interrupt, $invocationState, $structuredOutput);
        }

        $completedResults = $toolResults;
        $pendingInterrupts = [];
        $parallelTools = count($toolUses) > 1 && $this->toolExecutor instanceof ConcurrentToolExecutor;
        $interruptResult = function (
            int $index,
            InterruptException $error
        ) use (
            $assistantMessage,
            $invocationState,
            $structuredOutput,
            &$pendingInterrupts,
        ): AgentResult {
            $pendingInterrupts[$index] = $error->interrupts;

            return new AgentResult(
                lastMessage: $assistantMessage,
                stopReason: StopReason::Interrupt,
                messages: $this->messages,
                invocationState: $invocationState->all(),
                structuredOutput: $structuredOutput,
                interrupts: $error->interrupts,
                metrics: $this->eventLoopMetrics,
                invocationContext: $this->activeInvocationContext,
            );
        };
        $execute = function (
            ToolUseBlock $toolUse,
            int $index
        ) use (
            $registry,
            $invocationState,
            $interruptResult,
            $parallelTools,
            &$completedResults,
        ): Generator {
            $toolScope = $parallelTools ? CancellationScope::current() : null;
            $toolSignal = $toolScope === null ? null : new AmpCancellationSignal($toolScope);
            while (true) {
                if ($this->isCancelled()) {
                    $result = new ToolResultBlock($toolUse->toolUseId, 'error', [new TextBlock('Tool execution cancelled')]);
                    $completedResults[] = $result;
                    yield new AgentEvent('toolResult', $result->toArray());

                    return $result;
                }
                $selectedTool = $registry->get($toolUse->name);
                $beforeToolCall = new BeforeToolCallEvent(
                    $this,
                    $toolUse,
                    $selectedTool,
                    $invocationState,
                    cancellationSignal: $toolSignal,
                );
                $beforeToolStartedAt = $this->eventLoopMetrics->now();
                $interrupts = $this->dispatchToolCallHooks($beforeToolCall, $toolScope);
                if ($interrupts !== []) {
                    $error = new InterruptException($interrupts[0], array_slice($interrupts, 1));
                    $interrupted = $interruptResult($index, $error);
                    $this->closeInterruptedToolAttempt(
                        $toolUse,
                        $selectedTool,
                        $invocationState,
                        $error,
                        $beforeToolStartedAt,
                        cancellation: $toolScope,
                    );

                    return $interrupted;
                }

                $effectiveToolUse = $beforeToolCall->toolUse;
                if ($effectiveToolUse->toolUseId !== $toolUse->toolUseId) {
                    $effectiveToolUse = new ToolUseBlock(
                        $effectiveToolUse->name,
                        $toolUse->toolUseId,
                        $effectiveToolUse->input,
                        $effectiveToolUse->reasoningSignature,
                    );
                }
                $effectiveTool = $beforeToolCall->selectedTool;
                if ($effectiveToolUse->name !== $toolUse->name && ($effectiveTool === null || $effectiveTool === $selectedTool)) {
                    $effectiveTool = $registry->get($effectiveToolUse->name);
                }
                $effectiveTool ??= $effectiveToolUse->name === $toolUse->name ? $selectedTool : null;

                $cancel = $beforeToolCall->cancel !== false
                    ? $beforeToolCall->cancel
                    : $beforeToolCall->cancelTool;
                if ($cancel === false && $this->isCancelled()) {
                    $cancel = 'Tool execution cancelled';
                }
                $background = $this->backgroundTasks;
                $route = $cancel === false ? $background?->route($effectiveToolUse, $selectedTool, $effectiveTool) : null;
                $effectiveToolUse = $route->toolUse ?? $effectiveToolUse;
                if ($background !== null && $route?->background === true && $effectiveTool instanceof Tool) {
                    $result = $background->submit(
                        $effectiveToolUse,
                        $invocationState,
                        fn (TaskExecution $task): ToolResultBlock => $this->executeBackgroundTask($effectiveTool, $task),
                        $this->activeInvocationContext,
                    );
                    $completedResults[] = $result;
                    yield new AgentEvent('toolResult', $result->toArray());

                    return $result;
                }
                $cancelMessage = null;
                $toolStartedAt = $this->eventLoopMetrics->now();
                $toolTrace = new Trace(
                    sprintf('Tool %s', $effectiveToolUse->name),
                    startTime: $toolStartedAt,
                );

                try {
                    if ($cancel !== false) {
                        $cancelMessage = is_string($cancel)
                            ? $cancel
                            : 'tool cancelled by hook';
                        $result = new ToolResultBlock(
                            toolUseId: $effectiveToolUse->toolUseId,
                            status: 'error',
                            content: [new TextBlock($cancelMessage)],
                        );
                    } elseif ($route?->error !== null) {
                        $result = new ToolResultBlock($effectiveToolUse->toolUseId, 'error', [new TextBlock($route->error)]);
                    } else {
                        $result = yield from $this->invokeResolvedTool(
                            $effectiveToolUse,
                            $effectiveTool,
                            $invocationState,
                            foregroundCancellation: $toolSignal,
                        );
                    }
                } catch (CancelledException $error) {
                    if (!$this->isCancelled()) {
                        throw $error;
                    }
                    $cancelMessage = 'Tool execution cancelled';
                    $result = new ToolResultBlock($effectiveToolUse->toolUseId, 'error', [new TextBlock($cancelMessage)], $error);
                } catch (InterruptException $exception) {
                    $interrupted = $interruptResult($index, $exception);
                    $this->closeInterruptedToolAttempt(
                        $effectiveToolUse,
                        $effectiveTool,
                        $invocationState,
                        $exception,
                        $toolStartedAt,
                        $toolTrace,
                        $toolScope,
                    );

                    return $interrupted;
                }

                $afterToolCall = new AfterToolCallEvent(
                    $this,
                    $effectiveToolUse,
                    $result,
                    $effectiveTool,
                    $invocationState,
                    $result->error,
                    $cancelMessage,
                    $cancel !== false ? null : $this->eventLoopMetrics->now() - $toolStartedAt,
                );
                $afterToolInterrupts = $this->dispatchToolCallHooks($afterToolCall, $toolScope);
                $this->assertNoUnexpectedInterrupts(
                    $afterToolInterrupts,
                    'afterToolCall',
                );
                $result = $afterToolCall->result;
                if ($result->toolUseId !== $toolUse->toolUseId) {
                    $result = new ToolResultBlock($toolUse->toolUseId, $result->status, $result->content, $result->error);
                }
                $this->eventLoopMetrics->addToolUsage(
                    $effectiveToolUse,
                    $this->eventLoopMetrics->now() - $toolStartedAt,
                    $toolTrace,
                    $result->status === 'success',
                    new Message(Role::User, [$result]),
                );

                if ($afterToolCall->retry && $cancel === false && !$this->isCancelled()) {
                    $toolUse = $effectiveToolUse;
                    continue;
                }

                $completedResults[] = $result;
                yield new AgentEvent('toolResult', $result->toArray());

                return $result;
            }
        };

        $results = null;
        try {
            if ($beforeTools->cancel !== false || $this->isCancelled()) {
                $this->toolBatchSkipped = $this->isCancelled();
                $cancelMessage = is_string($beforeTools->cancel)
                    ? $beforeTools->cancel
                    : ($this->isCancelled() ? 'Tool execution cancelled' : 'Tool cancelled by hook');
                foreach ($toolUses as $toolUse) {
                    $result = new ToolResultBlock($toolUse->toolUseId, 'error', [new TextBlock($cancelMessage)]);
                    $completedResults[] = $result;
                    yield new AgentEvent('toolResult', $result->toArray());
                }
                $results = $completedResults;
            } elseif ($this->toolExecutor instanceof ConcurrentToolExecutor) {
                $results = yield from $this->toolExecutor->execute($toolUses, $toolResults, $execute, $this->currentCancellationSignal());
            } else {
                $results = yield from $this->toolExecutor->execute($toolUses, $toolResults, $execute);
            }
        } finally {
            $orderedResults = self::orderToolResults($assistantMessage, is_array($results) ? $results : $completedResults);
            $afterTools = new AfterToolsEvent($this, new Message(Role::User, $orderedResults), $invocationState);
            ksort($pendingInterrupts);
            $interrupts = array_merge(...$pendingInterrupts) ?: ($results instanceof AgentResult ? $results->interrupts : []);
            try {
                $afterInterrupts = $this->hooks->dispatch($afterTools);
                $this->assertNoUnexpectedInterrupts($afterInterrupts, 'afterTools');
            } finally {
                if ($interrupts !== []) {
                    $completedIds = array_fill_keys(array_column($orderedResults, 'toolUseId'), true);
                    $remaining = array_values(array_filter(
                        $toolUses,
                        static fn (ToolUseBlock $toolUse): bool => !isset($completedIds[$toolUse->toolUseId]),
                    ));
                    $this->registerInterrupts($interrupts, new PendingInvocation(
                        stage: 'before_tool_call',
                        snapshot: $this->captureSnapshot(),
                        options: $options,
                        invocationState: $invocationState->all(),
                        iteration: $iteration,
                        structuredOutputRequest: $structuredOutputRequest,
                        lastMessage: $assistantMessage,
                        structuredOutput: $structuredOutput,
                        toolResults: $orderedResults,
                        remainingToolUses: $remaining,
                        invocationContext: $this->activeInvocationContext,
                        structuredOutputRetry: $structuredOutputRetry,
                    ));
                }
            }
        }

        if ($interrupts !== [] || $results instanceof AgentResult) {
            yield $this->interruptEvent();

            return $this->finalizeResult($assistantMessage, StopReason::Interrupt, $invocationState, $structuredOutput);
        }

        if (
            $structuredOutputRequest !== null && !$this->isCancelled()
            && $this->structuredOutputToolIds($assistantMessage) !== []
            && $this->structuredOutputMessage($assistantMessage, $orderedResults) === null
        ) {
            $this->activeInvocationContext?->recordStructuredOutputFailure();
        }

        if ($afterTools->endTurn !== false && $afterTools->endTurn !== []) {
            yield $this->appendMessageEvent(new Message(Role::User, $orderedResults), $invocationState);
            $endTurn = $afterTools->endTurn;
            $finalMessage = Message::assistant($endTurn === true ? 'Turn ended early by hook after tool execution' : $endTurn);
            yield $this->appendMessageEvent($finalMessage, $invocationState);

            return $this->finalizeResult($finalMessage, StopReason::EndTurn, $invocationState, $structuredOutput);
        }

        return $orderedResults;
    }

    /**
     * @param list<ToolResultBlock> $results
     * @return list<ToolResultBlock>
     */
    private static function orderToolResults(Message $assistantMessage, array $results): array
    {
        $positions = array_flip(array_column($assistantMessage->toolUses(), 'toolUseId'));
        usort($results, static fn (ToolResultBlock $left, ToolResultBlock $right): int =>
            ($positions[$left->toolUseId] ?? PHP_INT_MAX) <=> ($positions[$right->toolUseId] ?? PHP_INT_MAX));

        return $results;
    }

    /** @return list<Interrupt> */
    private function dispatchToolCallHooks(BeforeToolCallEvent|AfterToolCallEvent $event, ?Cancellation $scope): array
    {
        $bridge = $scope === null && $this->invocationCancellation !== null && $this->toolExecutor instanceof ConcurrentToolExecutor
            ? new CancellationBridge($this->invocationCancellation) : null;
        try {
            return $this->hooks->dispatch($event, $scope ?? $bridge?->cancellation());
        } catch (CancelledException $error) {
            if (!$this->isCancelled()) {
                throw $error;
            }

            return [];
        } finally {
            $bridge?->close();
        }
    }

    private function closeInterruptedToolAttempt(
        ToolUseBlock $toolUse,
        ?Tool $tool,
        StateStore $invocationState,
        InterruptException $exception,
        float $startedAt,
        ?Trace $trace = null,
        ?Cancellation $cancellation = null,
    ): void {
        $duration = $this->eventLoopMetrics->now() - $startedAt;
        $trace ??= new Trace(sprintf('Tool %s', $toolUse->name), startTime: $startedAt);
        // Pair the attempt's hooks before suspension, but never publish this placeholder
        // as a completed result or honor retry: the pending tool must still resume.
        try {
            $interrupts = $this->dispatchToolCallHooks(new AfterToolCallEvent(
                $this,
                $toolUse,
                new ToolResultBlock($toolUse->toolUseId, 'error', [], $exception),
                $tool,
                $invocationState,
                error: $exception,
                duration: $duration,
            ), $cancellation);
            $this->assertNoUnexpectedInterrupts($interrupts, 'afterToolCall');
        } finally {
            $this->eventLoopMetrics->addToolUsage($toolUse, $duration, $trace, false);
        }
    }

    /**
     * @param (\Closure(Tool): bool)|null $allowNestedTool
     * @return Generator<int, object, mixed, ToolResultBlock>
     */
    private function invokeResolvedTool(
        ToolUseBlock $toolUse,
        ?Tool $tool,
        StateStore $invocationState,
        ?TaskExecution $task = null,
        ?ToolContext $nested = null,
        ?\Closure $allowNestedTool = null,
        ?CancellationSignal $foregroundCancellation = null,
    ): Generator {
        $interruptState = $task->interruptState ?? $nested->interruptState
            ?? ($nested === null ? $this->interruptState : new InterruptState());
        $cancelSignal = $task ?? $nested->cancellationSignal ?? $foregroundCancellation ?? $this->currentCancellationSignal();
        $invocationContext = $task !== null ? $task->invocationContext : ($nested === null ? $this->activeInvocationContext : $nested->invocationContext);
        $terminal = function (mixed $context) use ($interruptState, $cancelSignal, $invocationContext, $task, $allowNestedTool): Generator {
            if (!$context instanceof ExecuteToolContext) {
                throw new \TypeError(sprintf('ExecuteTool middleware must pass an ExecuteToolContext, got %s.', get_debug_type($context)));
            }
            if ($task !== null && $this->backgroundTasks?->allowed($context->tool) !== true) {
                throw new ToolException('ExecuteTool middleware selected a tool that cannot run in the background.');
            }
            if ($allowNestedTool !== null && $context->tool !== null && !$allowNestedTool($context->tool)) {
                throw new ToolException('The selected tool cannot run inside a programmatic call.');
            }

            return yield from $this->executeResolvedTool(new ToolContext(
                $context->toolUse,
                $this,
                $context->invocationState,
                $cancelSignal,
                $interruptState,
                $invocationContext,
            ), $context->tool);
        };
        $context = new ExecuteToolContext($this, $tool, $toolUse, $invocationState, $cancelSignal, $interruptState, $invocationContext);
        $stage = MiddlewareStages::executeTool();

        return $this->middlewareRegistry->hasHandlers($stage)
            ? yield from $this->middlewareRegistry->invoke($stage, $context, $terminal)
            : yield from $terminal($context);
    }

    /**
     * Execute a nested tool without adding a model turn or conversation messages.
     * @internal
     * @param \Closure(Tool): bool $allowed
     */
    public function executeNestedTool(ToolContext $scope, \Closure $allowed): ToolResultBlock
    {
        if ($scope->agent !== $this) {
            throw new \InvalidArgumentException('The nested tool context belongs to another agent.');
        }
        $use = $scope->toolUse;
        $state = $scope->invocationState;
        $selected = $this->toolRegistry->get($use->name);
        do {
            $started = $this->eventLoopMetrics->now();
            $trace = new Trace('Tool ' . $use->name, startTime: $started);
            $before = new BeforeToolCallEvent($this, $use, $selected, $state, $scope->invocationContext, $scope->cancellationSignal);
            try {
                if ($scope->cancellationSignal?->isCancelled()) {
                    throw new ToolException('Tool execution cancelled.');
                }
                $interrupts = $this->hooks->dispatch($before);
                if ($interrupts !== []) {
                    throw new InterruptException($interrupts[0], array_slice($interrupts, 1));
                }
                $cancel = $before->cancel !== false ? $before->cancel : $before->cancelTool;
                if ($cancel !== false) {
                    throw new ToolException(is_string($cancel) ? $cancel : 'Tool call cancelled by a hook.');
                }
                $effective = $before->selectedTool ?? $this->toolRegistry->get($before->toolUse->name);
                $stream = $this->invokeResolvedTool($before->toolUse, $effective, $state, nested: $scope, allowNestedTool: $allowed);
                foreach ($stream as $_event) {
                    if ($scope->cancellationSignal?->isCancelled()) {
                        throw new ToolException('Tool execution cancelled.');
                    }
                }
                $result = $stream->getReturn();
            } catch (\Throwable $error) {
                $message = $error instanceof InterruptException
                    ? sprintf('Tool "%s" requires approval. Call it directly.', $use->name)
                    : $error->getMessage();
                $result = new ToolResultBlock($use->toolUseId, 'error', [new TextBlock($message)], $error);
            }
            $duration = $this->eventLoopMetrics->now() - $started;
            $after = new AfterToolCallEvent(
                $this,
                $before->toolUse,
                $result,
                $before->selectedTool,
                $state,
                $result->error,
                duration: $duration,
                invocationContext: $scope->invocationContext
            );
            try {
                $this->assertNoUnexpectedInterrupts($this->hooks->dispatch($after), 'afterToolCall');
            } finally {
                $this->eventLoopMetrics->addToolUsage($use, $duration, $trace, $after->result->status === 'success');
            }
        } while ($after->retry && !$scope->cancellationSignal?->isCancelled());

        return $after->result;
    }

    private function executeBackgroundTask(Tool $tool, TaskExecution $task): ToolResultBlock
    {
        do {
            $task->cancellation->throwIfRequested();
            $startedAt = $this->eventLoopMetrics->now();
            $stream = $this->invokeResolvedTool($task->toolUse, $tool, $task->invocationState, $task);
            foreach ($stream as $event) {
                $task->cancellation->throwIfRequested();
                $this->emit($event);
            }
            $result = $stream->getReturn();
            $after = new AfterToolCallEvent(
                $this,
                $task->toolUse,
                $result,
                $tool,
                $task->invocationState,
                $result->error,
                duration: $this->eventLoopMetrics->now() - $startedAt,
                invocationContext: $task->invocationContext,
            );
            $this->assertNoUnexpectedInterrupts($this->hooks->dispatch($after), 'afterToolCall');
        } while ($after->retry && !$task->isCancelled());

        return $after->result;
    }

    /** @return Generator<int, object, mixed, ToolResultBlock> */
    private function executeResolvedTool(
        ToolContext $context,
        ?Tool $tool,
    ): Generator {
        $toolUse = $context->toolUse;
        if (!$tool instanceof Tool) {
            return new ToolResultBlock(
                toolUseId: $toolUse->toolUseId,
                status: 'error',
                content: [
                    new TextBlock('Error: Unknown tool ' . $toolUse->name),
                ],
                error: new ToolException('Unknown tool ' . $toolUse->name),
            );
        }

        $generator = $tool->stream($context);
        foreach ($generator as $toolEvent) {
            if ($toolEvent instanceof ToolStreamEvent) {
                yield new AgentEvent(
                    'toolStreamUpdate',
                    $toolEvent->toArray(),
                );
            }
        }

        return $generator->getReturn();
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>>|array{checkpointResume: array<string, mixed>} $input
     */
    private function consumeCheckpointResume(string|ContentBlock|array $input): bool
    {
        if (!is_array($input) || array_is_list($input) || !array_key_exists('checkpointResume', $input)) {
            return false;
        }

        if (!$this->checkpointing) {
            throw new \InvalidArgumentException(
                'Received checkpointResume block but agent was created with checkpointing=False. '
                . 'Pass checkpointing=True when constructing the Agent.',
            );
        }

        $payload = $input['checkpointResume'];
        if (!is_array($payload) || !array_key_exists('checkpoint', $payload) || !is_array($payload['checkpoint'])) {
            throw new \InvalidArgumentException('checkpoint | missing required key in checkpointResume block');
        }

        /** @var array<string, mixed> $checkpoint */
        $checkpoint = $payload['checkpoint'];
        $this->resumeCheckpoint = Checkpoint::fromArray($checkpoint);

        return true;
    }

    private function applyCheckpointResume(): void
    {
        $resume = $this->resumeCheckpoint;
        if (!$resume instanceof Checkpoint) {
            return;
        }

        $this->resumeCheckpoint = null;
        $this->checkpointCycleIndex = $resume->position === CheckpointPosition::AfterTools
            ? $resume->cycleIndex + 1
            : $resume->cycleIndex;
        $this->checkpointResumePosition = $resume->position;
    }

    private function afterModelCheckpoint(): ?Checkpoint
    {
        if (!$this->checkpointing || $this->isCancelled()) {
            return null;
        }

        $resumePosition = $this->checkpointResumePosition;
        $this->checkpointResumePosition = null;
        if ($resumePosition === CheckpointPosition::AfterModel) {
            return null;
        }

        return new Checkpoint(CheckpointPosition::AfterModel, $this->checkpointCycleIndex);
    }

    private function afterToolsCheckpoint(): ?Checkpoint
    {
        if (!$this->checkpointing) {
            return null;
        }

        $cycleIndex = $this->checkpointCycleIndex;
        $this->checkpointCycleIndex = $cycleIndex + 1;

        return new Checkpoint(CheckpointPosition::AfterTools, $cycleIndex);
    }

    private function abandonPendingContinuation(): void
    {
        Continuation::abandon(
            $this->pendingContinuationEvent,
            new \RuntimeException('Continuation was not incorporated into agent history'),
        );
        $this->pendingContinuationEvent = null;
        $this->pendingContinuationMessages = null;
    }

    /** @return list<Message>|null */
    private function prepareModelContinuation(BeforeModelCallEvent $event): ?array
    {
        $deferred = [];
        try {
            return Continuation::prepare($event, $deferred, null);
        } catch (\Throwable $error) {
            Continuation::abandon($event, $error);
            throw $error;
        }
    }

    private function settleContinuation(AfterInvocationEvent $event, StopReason $stopReason): void
    {
        if (
            $stopReason !== StopReason::EndTurn
            && $stopReason !== StopReason::StopSequence
            && $stopReason !== StopReason::Interrupt
        ) {
            Continuation::abandon(
                $event,
                new \RuntimeException('Continuation abandoned after ' . $stopReason->value),
            );
        }

        try {
            $messages = Continuation::prepare($event, $this->deferredContinuations, $stopReason) ?? [];
            if ($messages !== []) {
                $this->pendingContinuationMessages = $messages;
                $this->pendingContinuationEvent = $event;
                // Prepared continuations stay deferred; only explicit resume input enters the stage context.
                if ($event->resume !== null && !$this->interruptState->isActivated()) {
                    $this->resumeInput = $event->resume;
                }

                return;
            }
            if ($event->resume !== null) {
                $this->resumeInput = $event->resume;
            }
        } catch (\Throwable $error) {
            Continuation::abandon($event, $error);
            $this->pendingContinuationEvent = null;
            $this->pendingContinuationMessages = null;
            throw $error;
        }
    }

    /**
     * @param list<Message> $messages
     * @return list<AgentEvent>
     */
    private function appendContinuationMessages(
        array $messages,
        ?StateStore $invocationState,
        ?\Strands\Hooks\ContinuationHost $event,
    ): array {
        $added = [];
        foreach ($messages as $message) {
            $last = $this->messages[count($this->messages) - 1] ?? null;
            if (!$last instanceof Message || $last->role !== $message->role) {
                $stored = $this->withMessageId($message);
                $this->messages[] = $stored;
                $added[] = $stored;
                continue;
            }

            $merged = $this->withMessageId(new Message(
                $last->role,
                [...$last->content, ...$message->content],
                $last->metadata,
                $last->trackingId,
            ));
            $this->messages[count($this->messages) - 1] = $merged;
            if ($added !== [] && $added[array_key_last($added)] === $last) {
                $added[array_key_last($added)] = $merged;
            } else {
                $added[] = $merged;
            }
        }

        Continuation::markAppended($event);
        $events = [];
        foreach ($added as $message) {
            $this->autoSyncSession();
            $messageAddedInterrupts = $this->hooks->dispatch(
                new MessageAddedEvent($this, $message, $invocationState),
            );
            $this->assertNoUnexpectedInterrupts($messageAddedInterrupts, 'messageAdded');
            $events[] = new AgentEvent('messageAdded', $message->toArray());
        }

        return $events;
    }

    /** @return Generator<int, object, mixed, AgentResult> */
    private function finishToolCancellation(
        Message $assistantMessage,
        StateStore $invocationState,
        mixed $structuredOutput,
        bool $preservePending = false,
    ): Generator {
        if ($this->cancelMessage !== null) {
            $assistantMessage = Message::assistant($this->cancelMessage);
            yield $this->appendMessageEvent($assistantMessage, $invocationState);
        }

        return $this->finalizeResult(
            $assistantMessage,
            StopReason::Cancelled,
            $invocationState,
            $structuredOutput,
            preservePending: $preservePending,
        );
    }

    private function finalizeResult(
        Message $lastMessage,
        StopReason $stopReason,
        StateStore $invocationState,
        mixed $structuredOutput = null,
        ?Checkpoint $checkpoint = null,
        bool $preservePending = false,
    ): AgentResult {
        $historyMessage = $this->messages[count($this->messages) - 1] ?? null;
        if (
            $historyMessage !== null && $lastMessage->trackingId === null &&
            $historyMessage->role === $lastMessage->role && $historyMessage->content === $lastMessage->content
        ) {
            $lastMessage = $historyMessage;
        }
        $state = $invocationState->all();
        $agentResult = new AgentResult(
            lastMessage: $lastMessage,
            stopReason: $stopReason,
            messages: $this->messages,
            invocationState: $state,
            structuredOutput: $structuredOutput,
            interrupts: $stopReason === StopReason::Interrupt
                ? $this->interruptState->unanswered()
                : [],
            metrics: $this->eventLoopMetrics,
            state: $state,
            checkpoint: $checkpoint,
            cancelSignalSet: $this->isCancelled(),
            invocationContext: $this->activeInvocationContext,
        );
        $this->preservePendingOnCompletion = $preservePending;

        return $agentResult;
    }

    /** Invocation hooks remain outside the AgentStream chain, including short-circuits. */
    private function completeInvocationPass(AgentResult $agentResult, StateStore $invocationState): AgentResult
    {
        $preservePending = $this->preservePendingOnCompletion;
        $this->preservePendingOnCompletion = false;
        $stopReason = $agentResult->stopReason;
        if (
            !$preservePending && $stopReason !== StopReason::Interrupt && $stopReason !== StopReason::Checkpoint
            && $this->conversationManager instanceof SlidingWindowConversationManager
        ) {
            $this->messages = $this->conversationManager->applyManagement($this->messages);
        }
        $afterInvocation = new AfterInvocationEvent(
            $this,
            $agentResult->lastMessage,
            $agentResult,
            $invocationState,
        );
        $this->invocationCleanupDispatched = true;
        $afterInvocationInterrupts = $this->hooks->dispatch($afterInvocation);
        $this->assertNoUnexpectedInterrupts(
            $afterInvocationInterrupts,
            'afterInvocation',
        );
        $this->settleContinuation($afterInvocation, $stopReason);

        if ($stopReason !== StopReason::Interrupt && !$preservePending) {
            $this->interruptState->clear();
            $this->pendingInvocation = null;

            if ($this->model->isStateful()) {
                $this->messages = [];
            }
        }

        $this->structuredOutputActive = false;
        $this->autoSyncSession();

        $result = $afterInvocation->result ?? $agentResult;
        if (
            $result->cancelSignalSet === $this->isCancelled()
            && $result->invocationContext === $this->activeInvocationContext
        ) {
            return $result;
        }

        return new AgentResult(
            lastMessage: $result->lastMessage,
            stopReason: $result->stopReason,
            messages: $result->messages,
            invocationState: $result->invocationState,
            structuredOutput: $result->structuredOutput,
            interrupts: $result->interrupts,
            metrics: $result->metrics,
            state: $result->state,
            contextSize: $result->contextSize,
            projectedContextSize: $result->projectedContextSize,
            checkpoint: $result->checkpoint,
            cancelSignalSet: $this->isCancelled(),
            invocationContext: $this->activeInvocationContext,
        );
    }

    private function interruptEvent(): AgentEvent
    {
        return new AgentEvent(
            'interrupt',
            array_map(
                static fn (Interrupt $interrupt): array => $interrupt->toArray(),
                $this->interruptState->unanswered(),
            ),
        );
    }

    /** @param list<Interrupt> $interrupts */
    private function registerInterrupts(
        array $interrupts,
        PendingInvocation $pendingInvocation,
    ): void {
        $this->interruptState->activate($interrupts, preserveResponses: true);
        $this->pendingInvocation = $pendingInvocation;
        $this->autoSyncSession();
    }

    private function appendMessageEvent(
        Message $message,
        ?StateStore $invocationState = null,
    ): AgentEvent {
        $message = $this->withMessageId($message);
        $this->messages[] = $message;
        $this->autoSyncSession();
        $messageAddedInterrupts = $this->hooks->dispatch(
            new MessageAddedEvent($this, $message, $invocationState),
        );
        $this->assertNoUnexpectedInterrupts(
            $messageAddedInterrupts,
            'messageAdded',
        );

        return new AgentEvent('messageAdded', $message->toArray());
    }

    /**
     * @param list<Message> $original
     * @param list<Message> $prepared
     */
    private function dynamicTrailingBlockCount(array $original, array $prepared): int
    {
        for ($index = count($original) - 1; $index >= 0; $index--) {
            $message = $original[$index];
            if ($message->role !== Role::User) {
                continue;
            }
            $updated = $prepared[$index] ?? null;
            if (
                $updated === null || $updated->role !== Role::User ||
                array_slice($updated->content, 0, count($message->content)) !== $message->content
            ) {
                return 0;
            }

            return max(0, count($updated->content) - count($message->content));
        }

        return 0;
    }

    private function withMessageId(Message $message): Message
    {
        if ($message->trackingId !== null) {
            return $message;
        }
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        $id = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' .
            substr($hex, 16, 4) . '-' . substr($hex, 20);

        return new Message($message->role, $message->content, $message->metadata, $id);
    }

    private function emptyAssistantMessage(): Message
    {
        return Message::assistant('');
    }

    private function buildInvocationToolRegistry(
        ?InvokeOptions $options,
        ?StructuredOutputRequest $structuredOutputRequest,
    ): ToolRegistry {
        $tools = $options === null || $options->tools === null
            ? $this->toolRegistry->all()
            : $options->tools;
        $registry = new ToolRegistry($tools, sortToolSpecs: $this->config->sortTools);
        if ($structuredOutputRequest !== null) {
            $registry->add(new StructuredOutputTool($structuredOutputRequest->schema));
        }

        return $registry;
    }

    /** @return list<Message> */
    private function messagesForModel(bool $countModelCall = true): array
    {
        if ($this->model->isStateful()) {
            $message = $this->messages[count($this->messages) - 1] ?? null;

            return $message instanceof Message ? [$message] : [];
        }
        if ($this->conversationManager instanceof SlidingWindowConversationManager) {
            if ($countModelCall) {
                $this->messages = $this->conversationManager->beforeModelCall($this->messages, $this->model);
            }

            return $this->messages;
        }

        return $this->conversationManager->prepareMessages($this->messages);
    }

    private function resolveStructuredOutputRequest(
        ?InvokeOptions $options,
    ): ?StructuredOutputRequest {
        return StructuredOutputSchema::from(
            $options->structuredOutputSchema ?? $this->config->structuredOutputSchema,
            $options?->structuredOutputPrompt,
        );
    }

    private function useNativeStructuredOutput(
        ?InvokeOptions $options,
        ?StructuredOutputRequest $structuredOutputRequest,
    ): bool {
        return $structuredOutputRequest !== null &&
            (($options === null ? true : $options->useNativeStructuredOutput)) &&
            $this->model->supportsStructuredOutput();
    }

    /**
     * @param list<ToolResultBlock> $toolResults
     */
    private function structuredOutputMessage(
        Message $assistantMessage,
        array $toolResults,
    ): ?Message {
        $ids = $this->structuredOutputToolIds($assistantMessage);

        foreach ($toolResults as $result) {
            if (isset($ids[$result->toolUseId]) && $result->status === 'success') {
                return new Message(Role::Assistant, $result->content);
            }
        }

        return null;
    }

    /** @return array<string, true> */
    private function structuredOutputToolIds(Message $message): array
    {
        $ids = [];
        foreach ($message->toolUses() as $toolUse) {
            if ($toolUse->name === StructuredOutputTool::NAME) {
                $ids[$toolUse->toolUseId] = true;
            }
        }

        return $ids;
    }

    private function extractStructuredOutput(
        Message $message,
        ?StructuredOutputRequest $request,
    ): StructuredOutputValidationResult {
        return $request?->parseMessage($message) ?? StructuredOutputValidationResult::valid(null);
    }

    private function shouldRetryStructuredOutput(
        ?StructuredOutputRequest $request,
        StructuredOutputValidationResult $result,
        int $iteration,
        bool $retryAttempted,
    ): bool {
        $maxIterations = $this->config->maxIterations;

        return $request !== null && !$result->valid
            && ($maxIterations === null || $iteration < $maxIterations)
            && (!$retryAttempted || $this->activeInvocationContext?->hasStructuredOutputAttemptLimit() === true);
    }

    private function structuredOutputRetryMessage(
        ?StructuredOutputRequest $request,
        StructuredOutputValidationResult $result,
    ): Message {
        if ($request === null) {
            throw new \LogicException('Structured output retry requires a request.');
        }

        $error = $result->error ?? 'Unknown structured output validation error.';

        return Message::user(
            $request->prompt .
                "\n\nThe previous response did not match the structured output schema: " .
                $error .
                "\nReturn only valid JSON that conforms to this JSON Schema:\n" .
                Json::encode($request->schema),
        );
    }

    private function openInvocation(mixed $idempotencyToken): InvocationBegin
    {
        $begin = $this->concurrency->begin($idempotencyToken);
        if (!$begin->lockAcquired && !$begin->waitingOn instanceof InflightInvocation) {
            $exception = new ConcurrentInvocationException(
                'Agent is already processing an invocation.',
            );
            $this->concurrency->complete($begin->registeredToken, error: $exception);
            throw $exception;
        }

        return $begin;
    }

    private function replayInvocation(InflightInvocation $inflight): AgentResult
    {
        if (!$inflight->settled()) {
            throw new ConcurrentInvocationException(
                'Agent is already processing an invocation.',
            );
        }
        if ($inflight->error !== null) {
            throw $inflight->error;
        }
        if (!$inflight->result instanceof AgentResult) {
            throw new \Strands\Exceptions\IdempotencyAbortedException(
                'Primary invocation was aborted before producing a result.',
            );
        }
        ($this->callbackHandler)($inflight->result);

        return $inflight->result;
    }

    /** @return array{cancelled: bool, deferredCancel: bool, cancelMessage: ?string, cancellation: ?CancellationToken, cleanup: bool, preservePending: bool, state: ?StateStore, context: ?InvocationContext} */
    private function enterInvocation(): array
    {
        $frame = [
            'cancelled' => $this->cancelled,
            'deferredCancel' => $this->deferredCancel,
            'cancelMessage' => $this->cancelMessage,
            'cancellation' => $this->invocationCancellation,
            'cleanup' => $this->invocationCleanupDispatched,
            'preservePending' => $this->preservePendingOnCompletion,
            'state' => $this->activeInvocationState,
            'context' => $this->activeInvocationContext,
        ];
        // Unsafe reentry gets its own cancellation frame; the outer invocation is
        // restored on exit. Idle immediate cancellation still applies to the next call.
        if ($this->invocationDepth > 0) {
            $this->cancelled = false;
        }
        $this->deferredCancel = false;
        if (!$this->cancelled) {
            $this->cancelMessage = null;
        }
        $this->invocationDepth++;
        $this->invocationCleanupDispatched = false;

        return $frame;
    }

    /** @param array{cancelled: bool, deferredCancel: bool, cancelMessage: ?string, cancellation: ?CancellationToken, cleanup: bool, preservePending: bool, state: ?StateStore, context: ?InvocationContext} $frame */
    private function leaveInvocation(array $frame): void
    {
        if ($this->concurrency->mode() === ConcurrentInvocationMode::Throw) {
            $this->concurrency->releaseLock();
        }
        $this->invocationDepth--;
        if ($this->invocationDepth > 0) {
            $this->cancelled = $frame['cancelled'];
            $this->deferredCancel = $frame['deferredCancel'];
            $this->cancelMessage = $frame['cancelMessage'];
            $this->invocationCancellation = $frame['cancellation'];
            $this->invocationCleanupDispatched = $frame['cleanup'];
            $this->preservePendingOnCompletion = $frame['preservePending'];
            $this->activeInvocationState = $frame['state'];
            $this->activeInvocationContext = $frame['context'];

            return;
        }

        $this->cancelled = false;
        $this->deferredCancel = false;
        $this->cancelMessage = null;
        $this->invocationCancellation = null;
        $this->activeInvocationState = null;
        $this->activeInvocationContext = null;
    }

    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>>|array{checkpointResume: array<string, mixed>} $input
     * @return list<Message>
     */
    private function passMessages(string|ContentBlock|array $input): array
    {
        if ($input === [] || (is_array($input) && !array_is_list($input))) {
            return [];
        }

        $messages = Continuation::normalize($input);
        foreach ($messages as $message) {
            if (
                $message->role === Role::User
                && array_all(
                    $message->content,
                    static fn(ContentBlock $block): bool => $block instanceof TextBlock
                        && preg_match('/^\s*$/uD', $block->text) === 1,
                )
            ) {
                throw new \InvalidArgumentException(
                    'Input prompt is blank. Provide non-blank text or at least one non-text content block.',
                );
            }
        }

        return $messages;
    }

    private function redactLastUserMessage(string $text): void
    {
        for ($index = count($this->messages) - 1; $index >= 0; $index--) {
            $message = $this->messages[$index];
            if ($message->role !== Role::User) {
                continue;
            }

            $redacted = new Message(Role::User, [new TextBlock($text)], $message->metadata, $message->trackingId);
            array_splice($this->messages, $index, 1, [$redacted]);
            if ($this->config->sessionManager instanceof LifecycleSessionManager) {
                $this->config->sessionManager->onRedaction($this, $redacted);
            }
            $this->autoSyncSession();

            return;
        }
    }

    private static function resolveModel(Model|string $model): Model
    {
        return is_string($model) ? new BedrockModel(modelId: $model) : $model;
    }

    private function requireSessionManager(): \Strands\Session\SessionManager
    {
        $sessionManager = $this->config->sessionManager;
        if ($sessionManager === null) {
            throw new ConfigurationException('No session manager is configured.');
        }

        return $sessionManager;
    }

    private function autoRestoreSession(): void
    {
        if (
            !$this->config->autoLoadSession || $this->config->sessionManager === null ||
            $this->config->sessionManager instanceof LifecycleSessionManager
        ) {
            return;
        }

        try {
            $this->loadSession($this->config->autoSessionSnapshotId);
        } catch (\RuntimeException) {
        }
    }

    private function autoSyncSession(): void
    {
        if (
            !$this->config->autoSaveSession || $this->config->sessionManager === null ||
            $this->config->sessionManager instanceof LifecycleSessionManager
        ) {
            return;
        }

        $this->syncSession($this->config->autoSessionSnapshotId);
    }

    /**
     * @param list<string> $snapshots
     * @return list<string>
     */
    private function visibleSnapshotIds(array $snapshots): array
    {
        return array_values(array_filter(
            $snapshots,
            fn (string $snapshotId): bool => $snapshotId !== $this->config->autoSessionSnapshotId,
        ));
    }

    /** @param list<Interrupt> $interrupts */
    private function assertNoUnexpectedInterrupts(
        array $interrupts,
        string $phase,
    ): void {
        if ($interrupts === []) {
            return;
        }

        throw new ConfigurationException(
            sprintf(
                'Interrupts raised during %s are not supported by this runtime.',
                $phase,
            ),
        );
    }
}
