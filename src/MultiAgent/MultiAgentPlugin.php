<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

/**
 * Orchestrator-level plugin, extending a multi-agent orchestrator (Swarm, Graph).
 *
 * Mirrors upstream `MultiAgentPlugin`, the orchestrator-level counterpart to the agent-level
 * {@see \Strands\Plugins\Plugin}. Unlike an agent plugin it does not decorate a model, because an
 * orchestrator has no model of its own; its job is custom initialization plus hook registration.
 *
 * A plugin is initialized exactly once, when the orchestrator that owns it is constructed, never
 * per member and never per invocation.
 */
interface MultiAgentPlugin
{
    /**
     * Stable identifier. Two plugins sharing a name cannot be attached to the same orchestrator.
     */
    public function name(): string;

    /**
     * Custom initialization, invoked once when the plugin is attached to an orchestrator.
     *
     * Hooks declared through {@see self::hooks()} are registered by the orchestrator itself, so an
     * implementation only needs this for setup it cannot express as a hook.
     *
     * @param MultiAgentOrchestrator $orchestrator The orchestrator being initialized.
     */
    public function initializeMultiAgent(MultiAgentOrchestrator $orchestrator): void;

    /**
     * Hooks this plugin contributes, as `[eventType => callback]` pairs.
     *
     * The event type may be `"*"` to receive every event, matching
     * {@see MultiAgentHookRegistry::add()}.
     *
     * @return array<string, callable(MultiAgentEvent): mixed>
     */
    public function hooks(): array;
}
