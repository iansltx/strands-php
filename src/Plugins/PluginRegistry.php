<?php

declare(strict_types=1);

namespace Strands\Plugins;

use Strands\Agent\Agent;
use Strands\Interventions\InterventionHandler;
use Strands\Interventions\InterventionRegistry;
use Strands\Models\Model;

final class PluginRegistry
{
    /** @var array<string, Plugin> */
    private array $plugins = [];

    /** @param iterable<Plugin> $plugins */
    public function __construct(iterable $plugins = [])
    {
        foreach ($plugins as $plugin) {
            $this->add($plugin);
        }
    }

    public function add(Plugin $plugin): self
    {
        $name = $plugin->name();
        if ($name === "") {
            throw new \InvalidArgumentException("Plugin name cannot be empty.");
        }

        if (isset($this->plugins[$name])) {
            throw new \InvalidArgumentException(
                sprintf('Plugin "%s" is already registered.', $name),
            );
        }

        $this->plugins[$name] = $plugin;

        return $this;
    }

    public function has(string $name): bool
    {
        return isset($this->plugins[$name]);
    }

    public function get(string $name): ?Plugin
    {
        return $this->plugins[$name] ?? null;
    }

    public function remove(string $name): void
    {
        unset($this->plugins[$name]);
    }

    /** @return list<Plugin> */
    public function all(): array
    {
        return array_values($this->plugins);
    }

    public function decorateModel(Model $model): Model
    {
        foreach ($this->plugins as $plugin) {
            $model = $plugin->decorateModel($model);
        }

        return $model;
    }

    public function initialize(Agent $agent): void
    {
        $interventions = [];
        foreach ($this->plugins as $plugin) {
            if ($plugin instanceof InterventionHandler) {
                $interventions[] = $plugin;
            } elseif ($plugin instanceof RuntimePlugin) {
                $plugin->initialize($agent);
            }
        }
        if ($interventions !== []) {
            (new InterventionRegistry($interventions))->register($agent);
        }
    }
}
