<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

final class MultiAgentHookRegistry
{
    /** @var array<string, list<callable(MultiAgentEvent): void>> */
    private array $callbacks = [];

    /**
     * @param callable(MultiAgentEvent): void $callback
     * @return callable(): void
     */
    public function add(string $eventType, callable $callback): callable
    {
        if ($eventType === "") {
            throw new \InvalidArgumentException(
                "Multi-agent hook event type must be a non-empty string.",
            );
        }

        $this->callbacks[$eventType] ??= [];
        $this->callbacks[$eventType][] = $callback;
        $index = array_key_last($this->callbacks[$eventType]);

        return function () use ($eventType, $index): void {
            if (
                $index === null ||
                !isset($this->callbacks[$eventType][$index])
            ) {
                return;
            }

            $callbacks = $this->callbacks[$eventType];
            unset($callbacks[$index]);
            /** @var list<callable(MultiAgentEvent): void> $callbacks */
            $callbacks = array_values($callbacks);
            $this->callbacks[$eventType] = $callbacks;
        };
    }

    public function dispatch(MultiAgentEvent $event): void
    {
        foreach ($this->callbacksFor($event->type) as $callback) {
            $callback($event);
        }
    }

    /** @return list<callable(MultiAgentEvent): void> */
    private function callbacksFor(string $eventType): array
    {
        return array_merge(
            $this->callbacks[$eventType] ?? [],
            $this->callbacks["*"] ?? [],
        );
    }
}
