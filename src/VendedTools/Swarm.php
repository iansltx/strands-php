<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Amp\Future;
use Strands\Agent\Agent;
use Strands\MultiAgent\Spec\AgentSpec;
use Strands\MultiAgent\Spec\AgentSpecResolver;
use Strands\MultiAgent\Spec\Choice;
use Strands\MultiAgent\Spec\Fixed;
use Strands\MultiAgent\Spec\Inherit;
use Strands\MultiAgent\Spec\Open;
use Strands\MultiAgent\Spec\Preset;
use Strands\MultiAgent\Swarm as AgentSwarm;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;

/** Factory for a tool that runs a developer-constrained team of agents using handoffs. */
final class Swarm
{
    public const string DESCRIPTION = 'Assemble a team of agents that can hand a task off to one another. The entry-point '
        . 'agent starts the task. The team finishes when an agent replies without handing off.';

    /**
     * @param null|callable(AgentSpec<mixed, mixed, mixed>): (Agent|Future<Agent>) $builder
     * @param array<string, Preset> $presets
     * @param Open|Choice<mixed>|Fixed<mixed>|null $instructions
     * @param Choice<mixed>|Fixed<mixed>|Inherit|null $tools
     * @param Inherit|Choice<mixed>|Fixed<mixed>|null $model
     */
    public static function create(
        string $name = 'swarm',
        string $description = self::DESCRIPTION,
        ?callable $builder = null,
        array $presets = [],
        ?string $defaultPreset = null,
        Open|Choice|Fixed|null $instructions = null,
        Choice|Fixed|Inherit|null $tools = null,
        Inherit|Choice|Fixed|null $model = null,
        int $maxAgents = 20,
        int $maxHandoffs = 20,
        int $maxIterations = 20,
        float $executionTimeout = 900.0,
        float $nodeTimeout = 300.0,
        int $repetitiveHandoffDetectionWindow = 0,
        int $repetitiveHandoffMinUniqueAgents = 0,
    ): Tool {
        if (min($maxAgents, $maxHandoffs, $maxIterations) < 1) {
            throw new \InvalidArgumentException('Swarm limits for agents, handoffs, and iterations must be positive.');
        }
        foreach ([$executionTimeout, $nodeTimeout] as $timeout) {
            if (!is_finite($timeout) || $timeout <= 0.0) {
                throw new \InvalidArgumentException('Swarm timeouts must be finite and positive.');
            }
        }
        if ($repetitiveHandoffDetectionWindow < 0 || $repetitiveHandoffMinUniqueAgents < 0) {
            throw new \InvalidArgumentException('Swarm repetition settings must be non-negative.');
        }
        $resolver = new AgentSpecResolver($instructions ?? new Open(), $presets, $defaultPreset ?? array_key_first($presets), $tools, $model);
        $spec = new ToolSpec($name, $description, [
            'type' => 'object',
            'properties' => [
                'task' => ['type' => 'string', 'description' => 'The objective for the agent team.'],
                'entry_point' => ['type' => 'string', 'description' => 'The agent that starts the task. Defaults to the first agent.'],
                'agents' => MultiAgentTool::membersSchema($resolver, 1, $maxAgents),
            ],
            'required' => ['task', 'agents'],
        ]);

        return new MultiAgentTool($spec, 'swarm', static function (
            array $input,
            ToolContext $context,
            string $id,
        ) use (
            $resolver,
            $builder,
            $maxAgents,
            $maxHandoffs,
            $maxIterations,
            $executionTimeout,
            $nodeTimeout,
            $repetitiveHandoffDetectionWindow,
            $repetitiveHandoffMinUniqueAgents,
        ): AgentSwarm {
            $specs = $resolver->resolve($input['agents'] ?? null);
            if ($specs === [] || count($specs) > $maxAgents) {
                throw new \InvalidArgumentException(sprintf('Provide between one and %d swarm agents.', $maxAgents));
            }
            $entry = $input['entry_point'] ?? null;
            if ($entry !== null && (!is_string($entry) || !in_array($entry, array_column($specs, 'name'), true))) {
                throw new \InvalidArgumentException('The swarm entry point must name a declared agent.');
            }

            return new AgentSwarm(
                MultiAgentTool::buildAgents($specs, $builder, $context->agent, 'swarm'),
                entryMemberId: $entry,
                swarmId: $id,
                nodeTimeout: $nodeTimeout,
                executionTimeout: $executionTimeout,
                repetitiveHandoffDetectionWindow: $repetitiveHandoffDetectionWindow,
                repetitiveHandoffMinUniqueAgents: $repetitiveHandoffMinUniqueAgents,
                maxHandoffs: $maxHandoffs,
                maxIterations: $maxIterations,
            );
        });
    }
}
