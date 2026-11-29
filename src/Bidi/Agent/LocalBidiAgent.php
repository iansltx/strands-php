<?php

declare(strict_types=1);

namespace Strands\Bidi\Agent;

use Generator;
use Strands\Agent\AgentToolProxy;
use Strands\Agent\CancellationSignal;
use Strands\Agent\CancellationToken;
use Strands\Agent\DirectToolCalls;
use Strands\Agent\LocalAgent;
use Strands\Agent\Snapshot;
use Strands\Agent\StateStore;
use Strands\ContextManager\ContextManager;
use Strands\Conversation\NullConversationManager;
use Strands\Exceptions\ConcurrentInvocationException;
use Strands\Experimental\Hooks\BidiMessageAddedEvent;
use Strands\Hooks\HookOrder;
use Strands\Hooks\HookRegistry;
use Strands\Interrupt\Interrupt;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Sandbox\NotASandboxLocalEnvironment;
use Strands\Sandbox\Sandbox;
use Strands\Session\SessionManager;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\Storage;
use Strands\Telemetry\EventLoopMetrics;
use Strands\Tools\ToolRegistry;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;
use Strands\Types\SnapshotException;
use Strands\Experimental\Bidi\Agent\ToolExecutor;

/** @internal */
abstract class LocalBidiAgent implements LocalAgent
{
    /** @var list<Message> */
    private array $messages;

    private ToolRegistry $toolRegistry;

    private HookRegistry $hooks;

    private ToolExecutor $toolExecutor;

    protected bool $started = false;
    protected bool $deferredStop = false;
    protected bool $recordingTool = false;
    protected CancellationToken $cancellation;
    private readonly Sandbox $sandbox;
    private readonly Storage $storage;
    protected readonly EventLoopMetrics $metrics;
    public readonly StateStore $appState;

    /**
     * @param iterable<mixed> $tools
     * @param list<Message> $messages
     * @param string|list<ContentBlock>|null $systemPrompt
     * @param array<class-string, callable(object): void|list<callable(object): void>> $hooks
     * @param array<string, mixed> $state
     */
    public function __construct(
        iterable $tools = [],
        private string|array|null $systemPrompt = null,
        array $messages = [],
        public readonly string $id = "default",
        public readonly string $name = "Strands Agents",
        public readonly ?string $description = null,
        array $hooks = [],
        public array $state = [],
        ?ToolExecutor $toolExecutor = null,
        ?Sandbox $sandbox = null,
        ?Storage $storage = null,
        private readonly ?Model $auxModel = null,
    ) {
        if ($this->id === "") {
            throw new \InvalidArgumentException(
                "Bidi agent id cannot be empty.",
            );
        }
        if ($this->name === "") {
            throw new \InvalidArgumentException(
                "Bidi agent name cannot be empty.",
            );
        }

        $this->messages = array_values($messages);
        $this->appState = StateStore::sharing($this->state);
        $this->sandbox = $sandbox ?? new NotASandboxLocalEnvironment();
        $this->storage = $storage ?? new InMemoryStorage();
        $this->metrics = new EventLoopMetrics();
        $this->cancellation = new CancellationToken();
        $this->toolRegistry = new ToolRegistry($tools);
        foreach ($this->sandbox->getTools() as $tool) {
            if ($this->toolRegistry->get($tool->name()) === null) {
                $this->toolRegistry->add($tool);
            }
        }
        $this->toolExecutor = $toolExecutor ?? new ToolExecutor();
        $this->hooks = new HookRegistry();
        foreach ($hooks as $eventClass => $callbacks) {
            $callbackList = is_callable($callbacks) ? [$callbacks] : $callbacks;
            if (!is_iterable($callbackList)) {
                throw new \InvalidArgumentException(
                    "Bidi hook callbacks must be callable or iterable.",
                );
            }

            foreach ($callbackList as $callback) {
                if (!is_callable($callback)) {
                    throw new \InvalidArgumentException(
                        "Bidi hook callbacks must be callable.",
                    );
                }
                $this->addHook($eventClass, $callback);
            }
        }
    }

    public function auxModel(): ?Model
    {
        return $this->auxModel;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    /** @return string|list<ContentBlock>|null */
    public function systemPrompt(): string|array|null
    {
        return $this->systemPrompt;
    }

    /** @param string|list<ContentBlock>|null $systemPrompt */
    public function setSystemPrompt(string|array|null $systemPrompt): void
    {
        $this->systemPrompt = $systemPrompt;
    }

    /** @return list<ContentBlock>|null */
    public function systemPromptContent(): ?array
    {
        return is_string($this->systemPrompt) ? [new TextBlock($this->systemPrompt)] : $this->systemPrompt;
    }

    /** @internal */
    public function systemPromptText(): ?string
    {
        $content = $this->systemPromptContent();

        return $content === null ? null : new Message(Role::User, $content)->text();
    }

    /** @return list<Message> */
    public function messages(): array
    {
        return $this->messages;
    }

    /** @param list<Message> $messages */
    public function setMessages(array $messages): void
    {
        $this->messages = array_values($messages);
    }

    public function hooks(): HookRegistry
    {
        return $this->hooks;
    }

    public function toolRegistry(): ToolRegistry
    {
        return $this->toolRegistry;
    }

    public function toolExecutor(): ToolExecutor
    {
        return $this->toolExecutor;
    }

    /** @return list<ToolSpec> */
    public function toolSpecs(): array
    {
        return $this->toolRegistry->specs();
    }

    /** @return list<string> */
    public function toolNames(): array
    {
        return array_map(
            static fn(ToolSpec $spec): string => $spec->name,
            $this->toolSpecs(),
        );
    }

    public function sandbox(): Sandbox
    {
        return $this->sandbox;
    }

    public function storage(): Storage
    {
        return $this->storage;
    }

    public function contextManager(): ?ContextManager
    {
        return null;
    }

    public function sessionId(): ?string
    {
        return null;
    }

    public function sessionManager(): ?SessionManager
    {
        return null;
    }

    public function eventLoopMetrics(): EventLoopMetrics
    {
        return $this->metrics;
    }

    public function currentCancellationSignal(): CancellationSignal
    {
        return $this->cancellation;
    }

    public function isCancelled(): bool
    {
        return $this->cancellation->isCancelled();
    }

    public function cancel(
        ?string $message = null,
        bool $afterCurrentTools = false,
        bool $cancelBackgroundTasks = false,
    ): void {
        if ($cancelBackgroundTasks && !$this->started) {
            return;
        }
        if ($afterCurrentTools && $this->started) {
            $this->deferredStop = true;
            return;
        }
        $this->cancellation->cancel();
        $this->stop();
    }

    /** @internal */
    public function shouldStopAfterTools(): bool
    {
        return $this->deferredStop;
    }

    public function takeSnapshot(): Snapshot
    {
        return new Snapshot(
            $this->messages,
            $this->appState->all(),
            [],
            $this->systemPrompt,
            NullConversationManager::class,
        );
    }

    public function loadSnapshot(Snapshot $snapshot): void
    {
        $snapshot->validate();
        if ($snapshot->scope !== Snapshot::SCOPE_AGENT) {
            throw new SnapshotException('A Bidi agent requires an agent-scoped snapshot.');
        }
        if ($this->started) {
            throw new ConcurrentInvocationException('Stop the Bidi connection before loading a snapshot.');
        }
        $fields = $snapshot->fields();
        if (in_array(Snapshot::FIELD_MESSAGES, $fields, true)) {
            $this->messages = $snapshot->messages;
        }
        if (in_array(Snapshot::FIELD_STATE, $fields, true)) {
            $this->appState->replace($snapshot->appState);
        }
        if (in_array(Snapshot::FIELD_SYSTEM_PROMPT, $fields, true)) {
            $this->systemPrompt = $snapshot->systemPrompt;
        }
    }

    public function tool(bool $recordDirectCalls = false): AgentToolProxy
    {
        return new AgentToolProxy($this, $recordDirectCalls);
    }

    /** @param array<string, mixed> $input */
    public function callTool(string $name, array $input = [], bool $record = false): mixed
    {
        return DirectToolCalls::value($this, $name, $input, $record);
    }

    /** @param array<string, mixed> $input */
    public function callToolResult(string $name, array $input = [], bool $record = false): ToolResultBlock
    {
        return DirectToolCalls::result($this, $name, $input, $record);
    }

    /**
     * @param array<string, mixed> $input
     * @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock>
     */
    public function streamTool(string $name, array $input = [], bool $record = false): Generator
    {
        if (!$record) {
            return yield from DirectToolCalls::stream($this, $name, $input);
        }
        if ($this->started || $this->recordingTool) {
            throw new ConcurrentInvocationException('A Bidi connection or recorded tool call is already active.');
        }
        $this->recordingTool = true;
        try {
            return yield from DirectToolCalls::stream($this, $name, $input, record: $this->recordDirectToolCall(...));
        } finally {
            $this->recordingTool = false;
        }
    }

    private function recordDirectToolCall(ToolUseBlock $toolUse, ToolResultBlock $result): void
    {
        $this->appendMessages(new Message(Role::Assistant, [$toolUse]), new Message(Role::User, [$result]));
    }

    /**
     * @template TEvent of object
     * @param class-string<TEvent> $eventClass
     * @param callable(TEvent): void $callback
     * @return callable(): void
     */
    public function addHook(string $eventClass, callable $callback, int $order = HookOrder::DEFAULT): callable
    {
        return $this->hooks->add($eventClass, static function (object $event) use ($eventClass, $callback): void {
            if ($event instanceof $eventClass) {
                $callback($event);
            }
        }, $order);
    }

    /** @return list<Interrupt> */
    public function dispatch(object $event): array
    {
        return $this->hooks->dispatch($event);
    }

    abstract public function stop(): void;

    public function isStarted(): bool
    {
        return $this->started;
    }


    public function appendMessages(Message ...$messages): void
    {
        foreach ($messages as $message) {
            $this->messages[] = $message;
            $this->dispatch(new BidiMessageAddedEvent($this, $message));
        }
    }

    /** @internal Replace an in-flight message without changing its position in the conversation. */
    public function updateMessage(Message $message): void
    {
        if ($message->trackingId === null) {
            return;
        }
        foreach ($this->messages as $index => $current) {
            if ($current->trackingId === $message->trackingId) {
                $this->messages[$index] = $message;
                return;
            }
        }
    }
}
