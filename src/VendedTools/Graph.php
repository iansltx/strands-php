<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Amp\Future;
use Strands\Agent\Agent;
use Strands\MultiAgent\Graph as AgentGraph;
use Strands\MultiAgent\GraphBuilder;
use Strands\MultiAgent\Spec\AgentSpec;
use Strands\MultiAgent\Spec\AgentSpecResolver;
use Strands\MultiAgent\Spec\Choice;
use Strands\MultiAgent\Spec\Fixed;
use Strands\MultiAgent\Spec\Inherit;
use Strands\MultiAgent\Spec\Open;
use Strands\MultiAgent\Spec\Preset;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;

/** Factory for a tool that builds and runs a directed acyclic graph of agents. */
final class Graph
{
    public const string DESCRIPTION = 'Run a task across a directed acyclic graph of agents. Roots receive the task, '
        . 'and each downstream agent receives the results of its predecessors. Refer to nodes by name in the edges.';

    /**
     * @param null|callable(AgentSpec<mixed, mixed, mixed>): (Agent|Future<Agent>) $builder
     * @param array<string, Preset> $presets
     * @param Open|Choice<mixed>|Fixed<mixed>|null $instructions
     * @param Choice<mixed>|Fixed<mixed>|Inherit|null $tools
     * @param Inherit|Choice<mixed>|Fixed<mixed>|null $model
     */
    public static function create(
        string $name = 'graph',
        string $description = self::DESCRIPTION,
        ?callable $builder = null,
        array $presets = [],
        ?string $defaultPreset = null,
        Open|Choice|Fixed|null $instructions = null,
        Choice|Fixed|Inherit|null $tools = null,
        Inherit|Choice|Fixed|null $model = null,
        int $maxNodes = 20,
        int $maxEdges = 50,
        ?int $maxNodeExecutions = null,
        ?float $executionTimeout = 900.0,
        ?float $nodeTimeout = 300.0,
    ): Tool {
        if ($maxNodes < 2 || $maxEdges < 1 || ($maxNodeExecutions !== null && $maxNodeExecutions < 1)) {
            throw new \InvalidArgumentException('A graph requires a node limit of at least two and positive execution and edge limits.');
        }
        foreach ([$executionTimeout, $nodeTimeout] as $timeout) {
            if ($timeout !== null && (!is_finite($timeout) || $timeout <= 0.0)) {
                throw new \InvalidArgumentException('Graph timeouts must be finite and positive.');
            }
        }
        $resolver = new AgentSpecResolver($instructions ?? new Open(), $presets, $defaultPreset ?? array_key_first($presets), $tools, $model);
        $spec = new ToolSpec($name, $description, [
            'type' => 'object',
            'properties' => [
                'task' => ['type' => 'string', 'description' => 'The task to give to the entry-point nodes.'],
                'nodes' => MultiAgentTool::membersSchema($resolver, 2, $maxNodes),
                'edges' => [
                    'type' => 'array',
                    'maxItems' => $maxEdges,
                    'items' => [
                        'type' => 'object',
                        'properties' => ['from_node' => ['type' => 'string'], 'to_node' => ['type' => 'string']],
                        'required' => ['from_node', 'to_node'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['task', 'nodes', 'edges'],
        ]);

        return new MultiAgentTool($spec, 'graph', static function (
            array $input,
            ToolContext $context,
            string $id,
        ) use (
            $resolver,
            $builder,
            $maxNodes,
            $maxEdges,
            $maxNodeExecutions,
            $executionTimeout,
            $nodeTimeout,
        ): AgentGraph {
            $nodes = $resolver->resolve($input['nodes'] ?? null);
            if (count($nodes) < 2 || count($nodes) > $maxNodes) {
                throw new \InvalidArgumentException(sprintf('Provide between two and %d graph nodes.', $maxNodes));
            }
            $names = array_map(static fn (AgentSpec $node): string =>
                $node->name ?? throw new \LogicException('A graph node requires a name.'), $nodes);
            $edges = self::validateEdges($input['edges'] ?? null, $names, $maxEdges);
            $graph = GraphBuilder::create()->id($id)->maxSteps($maxNodeExecutions ?? PHP_INT_MAX);
            if ($executionTimeout !== null) {
                $graph->executionTimeout($executionTimeout);
            }
            if ($nodeTimeout !== null) {
                $graph->nodeTimeout($nodeTimeout);
            }
            foreach (MultiAgentTool::buildAgents($nodes, $builder, $context->agent, 'graph') as $nodeName => $agent) {
                $graph->addNode($nodeName, $agent);
            }
            foreach ($edges as [$from, $to]) {
                $graph->addEdge($from, $to);
            }
            $roots = array_values(array_diff($names, array_column($edges, 1)));
            $graph->startAt($roots[0] ?? throw new \LogicException('A graph requires an entry point.'))->entryPoints($roots);

            return $graph->build();
        });
    }

    /**
     * @param list<string> $nodes
     * @return list<array{string, string}>
     */
    private static function validateEdges(mixed $data, array $nodes, int $maxEdges): array
    {
        if (!is_array($data) || !array_is_list($data) || count($data) > $maxEdges) {
            throw new \InvalidArgumentException(sprintf('Provide a list of at most %d edges.', $maxEdges));
        }
        $edges = [];
        $incoming = array_fill_keys($nodes, 0);
        $successors = [];
        foreach ($data as $edge) {
            $from = is_array($edge) && is_string($edge['from_node'] ?? null) ? trim($edge['from_node']) : '';
            $to = is_array($edge) && is_string($edge['to_node'] ?? null) ? trim($edge['to_node']) : '';
            if (!isset($incoming[$from], $incoming[$to]) || $from === $to) {
                throw new \InvalidArgumentException('Every graph edge must connect two different declared nodes.');
            }
            $incoming[$to]++;
            $successors[$from][] = $to;
            $edges[] = [$from, $to];
        }
        $ready = array_values(array_filter($nodes, static fn (string $node): bool => $incoming[$node] === 0));
        for ($index = 0; $index < count($ready); $index++) {
            foreach ($successors[$ready[$index]] ?? [] as $next) {
                if (--$incoming[$next] === 0) {
                    $ready[] = $next;
                }
            }
        }
        if (count($ready) !== count($nodes)) {
            throw new \InvalidArgumentException('The graph edges form a cycle.');
        }

        return $edges;
    }
}
