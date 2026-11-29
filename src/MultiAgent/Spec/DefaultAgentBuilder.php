<?php

declare(strict_types=1);

namespace Strands\MultiAgent\Spec;

use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\LocalAgent;
use Strands\Models\Model;
use Strands\Plugins\InterventionPlugin;

/** @internal */
final class DefaultAgentBuilder
{
    /** @param AgentSpec<mixed, mixed, mixed> $spec */
    public static function build(AgentSpec $spec, LocalAgent $parent): Agent
    {
        $managed = $parent->contextManager()?->registeredTools() ?? [];
        $tools = [];
        foreach ($parent->toolRegistry()->all() as $tool) {
            if (!in_array($tool, $managed, true) && ($spec->tools === null || in_array($tool->name(), $spec->tools, true))) {
                $tools[] = $tool;
            }
        }
        $parentModel = $parent->model();
        $model = $spec->model ?? ($parentModel instanceof Model ? $parentModel : $parent->auxModel());
        if (!$model instanceof Model && !is_string($model)) {
            throw new \InvalidArgumentException('A delegated model must be a Model or a Bedrock model ID.');
        }
        if ($spec->instructions !== null && !is_string($spec->instructions)) {
            throw new \InvalidArgumentException('Delegated instructions must be a string.');
        }

        return new Agent(new AgentConfig(
            $model,
            tools: $tools,
            systemPrompt: $spec->instructions ?? '',
            contextManager: $model instanceof Model && $model->isStateful() ? false : 'auto',
            name: $spec->name ?? 'subagent',
            id: $spec->name ?? 'subagent',
            plugins: array_values(array_filter(
                $parent instanceof Agent ? $parent->pluginRegistry()->all() : [],
                static fn (object $plugin): bool => $plugin instanceof InterventionPlugin,
            )),
            callbackHandler: $parent instanceof Agent ? $parent->callbackHandler() : null,
            sandbox: $parent->sandbox(),
        ));
    }
}
