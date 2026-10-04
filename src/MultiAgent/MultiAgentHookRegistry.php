<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

final class MultiAgentHookRegistry
{
    /** @var array<string, list<callable(MultiAgentEvent): void>> */
    private array $callbacks = [];

    /** @var array<string, MultiAgentPlugin> */
    private array $plugins = [];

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

    /**
     * Attach a plugin, initializing it and registering its hooks exactly once.
     *
     * Mirrors upstream `_MultiAgentPluginRegistry.add_and_init`: the plugin is recorded under its
     * name, `initializeMultiAgent()` runs, and its declared hooks are registered afterwards so a
     * plugin's own initialization cannot race its hooks.
     *
     * @param MultiAgentOrchestrator $orchestrator The orchestrator the plugin is attached to.
     * @throws \InvalidArgumentException If a plugin with the same name is already registered.
     */
    public function addPlugin(
        MultiAgentPlugin $plugin,
        MultiAgentOrchestrator $orchestrator,
    ): void {
        $name = $plugin->name();
        if ($name === "") {
            throw new \InvalidArgumentException(
                "Multi-agent plugin name must be a non-empty string.",
            );
        }

        if (isset($this->plugins[$name])) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Multi-agent plugin "%s" is already registered.',
                    $name,
                ),
            );
        }

        $this->plugins[$name] = $plugin;
        $plugin->initializeMultiAgent($orchestrator);
        foreach ($plugin->hooks() as $eventType => $callback) {
            $this->add($eventType, $callback);
        }
    }

    /** @return list<MultiAgentPlugin> */
    public function plugins(): array
    {
        return array_values($this->plugins);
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
