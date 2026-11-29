<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Closure;
use DateTimeImmutable;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Messages\ContentBlock;

final class SteeringLedgerProvider implements SteeringContextProvider
{
    private Closure $clock;

    private string $sessionStart;

    /** @param null|callable(): string $clock */
    public function __construct(
        ?callable $clock = null,
        private readonly ?int $maxEntries = null,
    ) {
        if ($this->maxEntries !== null && $this->maxEntries < 1) {
            throw new \InvalidArgumentException('The steering ledger limit must be positive.');
        }
        $this->clock = $clock === null
            ? static fn(): string => (new DateTimeImmutable())->format(DATE_ATOM)
            : Closure::fromCallable($clock);
        $this->sessionStart = $this->now();
    }

    /** @return list<SteeringContextCallback> */
    public function contextCallbacks(): array
    {
        return [
            new SteeringContextCallback(
                BeforeToolCallEvent::class,
                function (object $event, SteeringContext $context): void {
                    if (!$event instanceof BeforeToolCallEvent) {
                        return;
                    }

                    $this->recordBeforeToolCall($event, $context);
                },
            ),
            new SteeringContextCallback(
                AfterToolCallEvent::class,
                function (object $event, SteeringContext $context): void {
                    if (!$event instanceof AfterToolCallEvent) {
                        return;
                    }

                    $this->recordAfterToolCall($event, $context);
                },
            ),
        ];
    }

    private function recordBeforeToolCall(
        BeforeToolCallEvent $event,
        SteeringContext $context,
    ): void {
        $ledger = $this->ledger($context);
        $input = is_array($event->toolUse->input)
            ? $event->toolUse->input
            : ['value' => $event->toolUse->input];

        $ledger['tool_calls'][] = [
            'timestamp' => $this->now(),
            'tool_use_id' => $event->toolUse->toolUseId,
            'tool_name' => $event->toolUse->name,
            'tool_args' => $input,
            'status' => 'pending',
        ];
        if ($this->maxEntries !== null && count($ledger['tool_calls']) > $this->maxEntries) {
            $ledger['tool_calls'] = array_slice($ledger['tool_calls'], -$this->maxEntries);
        }

        $context->set('ledger', $ledger);
    }

    private function recordAfterToolCall(
        AfterToolCallEvent $event,
        SteeringContext $context,
    ): void {
        $ledger = $this->ledger($context);
        $toolCalls = $ledger['tool_calls'];
        if (!is_array($toolCalls)) {
            return;
        }

        for ($index = count($toolCalls) - 1; $index >= 0; $index--) {
            $call = $toolCalls[$index] ?? null;
            if (!is_array($call)) {
                continue;
            }

            if (
                ($call['tool_use_id'] ?? null) !== $event->toolUse->toolUseId ||
                ($call['status'] ?? null) !== 'pending'
            ) {
                continue;
            }

            $call['completion_timestamp'] = $this->now();
            $call['status'] = $event->result->status;
            $call['result'] = array_map(
                static fn(ContentBlock $block): array => $block->toArray(),
                $event->result->content,
            );
            $call['error'] = $event->result->error?->getMessage();
            $toolCalls[$index] = $call;
            $ledger['tool_calls'] = array_values($toolCalls);
            $context->set('ledger', $ledger);

            return;
        }
    }

    /** @return array{session_start: string, tool_calls: list<array<string, mixed>>, conversation_history: list<mixed>, session_metadata: array<string, mixed>} */
    private function ledger(SteeringContext $context): array
    {
        $ledger = $context->get('ledger');
        if (!is_array($ledger)) {
            return $this->emptyLedger();
        }

        $toolCalls = $ledger['tool_calls'] ?? [];
        $conversationHistory = $ledger['conversation_history'] ?? [];
        $sessionMetadata = $ledger['session_metadata'] ?? [];

        return [
            'session_start' => isset($ledger['session_start'])
                ? (string) $ledger['session_start']
                : $this->sessionStart,
            'tool_calls' => is_array($toolCalls)
                ? array_values($toolCalls)
                : [],
            'conversation_history' => is_array($conversationHistory)
                ? array_values($conversationHistory)
                : [],
            'session_metadata' => is_array($sessionMetadata)
                ? $sessionMetadata
                : [],
        ];
    }

    /** @return array{session_start: string, tool_calls: list<array<string, mixed>>, conversation_history: list<mixed>, session_metadata: array<string, mixed>} */
    private function emptyLedger(): array
    {
        return [
            'session_start' => $this->sessionStart,
            'tool_calls' => [],
            'conversation_history' => [],
            'session_metadata' => [],
        ];
    }

    private function now(): string
    {
        return (string) ($this->clock)();
    }
}
