<?php

declare(strict_types=1);

namespace Strands\Agent;

use Generator;
use Strands\ContextManager\ContextManager;
use Strands\Bidi\Models\BidiModel;
use Strands\Experimental\Bidi\Models\BidiModel as LegacyBidiModel;
use Strands\Hooks\HookOrder;
use Strands\Hooks\HookRegistry;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Models\Model;
use Strands\Sandbox\Sandbox;
use Strands\Session\SessionManager;
use Strands\Storage\Storage;
use Strands\Telemetry\EventLoopMetrics;
use Strands\Tools\ToolRegistry;
use Strands\Tools\ToolStreamEvent;

/**
 * Locally accessible SDK agent capabilities, independent of the invocation API.
 * Message/prompt setters replace immutable PHP values instead of mutating Python lists.
 */
interface LocalAgent
{
    public StateStore $appState { get; }

    public function id(): string;

    public function name(): string;

    public function description(): ?string;

    /** @return list<Message> */
    public function messages(): array;

    /** @param list<Message> $messages */
    public function setMessages(array $messages): void;

    public function hooks(): HookRegistry;

    public function model(): Model|BidiModel|LegacyBidiModel;

    public function auxModel(): ?Model;

    /** @return string|list<ContentBlock>|null */
    public function systemPrompt(): string|array|null;

    /** @param string|list<ContentBlock>|null $systemPrompt */
    public function setSystemPrompt(string|array|null $systemPrompt): void;

    /** @return list<ContentBlock>|null */
    public function systemPromptContent(): ?array;

    public function toolRegistry(): ToolRegistry;

    /** @return list<string> */
    public function toolNames(): array;

    public function tool(bool $recordDirectCalls = false): AgentToolProxy;

    /** @param array<string, mixed> $input */
    public function callTool(string $name, array $input = [], bool $record = false): mixed;

    /** @param array<string, mixed> $input */
    public function callToolResult(string $name, array $input = [], bool $record = false): ToolResultBlock;

    /**
     * @param array<string, mixed> $input
     * @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock>
     */
    public function streamTool(string $name, array $input = [], bool $record = false): Generator;

    public function eventLoopMetrics(): EventLoopMetrics;

    public function sessionId(): ?string;

    public function sessionManager(): ?SessionManager;

    public function storage(): ?Storage;

    public function sandbox(): Sandbox;

    public function contextManager(): ?ContextManager;

    public function currentCancellationSignal(): ?CancellationSignal;

    public function isCancelled(): bool;

    public function cancel(
        ?string $message = null,
        bool $afterCurrentTools = false,
        bool $cancelBackgroundTasks = false,
    ): void;

    /**
     * @param callable(object): void $callback
     * @return callable(): void Unregister this callback.
     */
    public function addHook(string $eventClass, callable $callback, int $order = HookOrder::DEFAULT): callable;

    public function takeSnapshot(): Snapshot;

    public function loadSnapshot(Snapshot $snapshot): void;
}
