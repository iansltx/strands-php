<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Amp\Future;
use Closure;
use Generator;
use Strands\Agent\Agent;
use Strands\Agent\LocalAgent;
use Strands\Interrupt\InterruptException;
use Strands\Messages\ToolResultBlock;
use Strands\MultiAgent\Graph;
use Strands\MultiAgent\Spec\AgentSpec;
use Strands\MultiAgent\Spec\AgentSpecResolver;
use Strands\MultiAgent\Spec\DefaultAgentBuilder;
use Strands\MultiAgent\Spec\Open;
use Strands\MultiAgent\Swarm;
use Strands\Tools\ChildAgentToolRunner;
use Strands\Tools\SchemaValidator;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

/** @internal */
final readonly class MultiAgentTool implements Tool
{
    /** @param Closure(array<string, mixed>, ToolContext, string): (Graph|Swarm) $assemble */
    public function __construct(
        private ToolSpec $spec,
        private string $kind,
        private Closure $assemble,
    ) {
    }

    public function name(): string
    {
        return $this->spec->name;
    }

    public function description(): string
    {
        return $this->spec->description;
    }

    public function spec(): ToolSpec
    {
        return $this->spec;
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        $namespace = 'v1:' . $this->kind;
        $runner = new ChildAgentToolRunner($context, $namespace);
        $input = $context->toolUse->input;
        if (!is_array($input)) {
            return $runner->failed('The tool input must be an object.');
        }
        $error = SchemaValidator::validate($input, $this->spec->inputSchema);
        if ($error !== null) {
            return $runner->failed($error);
        }
        $task = $input['task'] ?? null;
        if (!is_string($task) || trim($task) === '') {
            return $runner->failed('Provide a non-empty task for the team.');
        }

        try {
            $team = ($this->assemble)($input, $context, $namespace . ':' . rawurlencode($context->toolUse->toolUseId));
            return yield from $runner->runTeam($team, $task);
        } catch (InterruptException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            return $runner->failed(ucfirst($this->kind) . ' error: ' . $exception->getMessage());
        }
    }

    /** @return array<string, mixed> */
    public static function membersSchema(AgentSpecResolver $resolver, int $minimum, int $maximum): array
    {
        return [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string'], ...$resolver->toSchemaProperties()],
                'required' => $resolver->instructions instanceof Open && $resolver->presets === []
                    ? ['name', 'instructions'] : ['name'],
                'additionalProperties' => false,
            ],
            'minItems' => $minimum,
            'maxItems' => $maximum,
        ];
    }

    /**
     * @param list<AgentSpec<mixed, mixed, mixed>> $specs
     * @param null|callable(AgentSpec<mixed, mixed, mixed>): (Agent|Future<Agent>) $builder
     * @return array<string, Agent>
     */
    public static function buildAgents(array $specs, ?callable $builder, LocalAgent $parent, string $kind): array
    {
        $agents = [];
        foreach ($specs as $spec) {
            $name = $spec->name ?? throw new \InvalidArgumentException('A team member requires a name.');
            $child = $builder === null ? DefaultAgentBuilder::build($spec, $parent) : $builder($spec);
            if ($child instanceof Future) {
                $child = $child->await();
            }
            if ($child === $parent || $child->isInvoking() || in_array($child, $agents, true)) {
                throw new \InvalidArgumentException('Each team member requires a distinct idle agent.');
            }
            foreach ($child->toolRegistry()->all() as $tool) {
                if (($tool instanceof self && $tool->kind === $kind) || ($kind === 'swarm' && $tool->name() === 'handoff_to_agent')) {
                    $child->toolRegistry()->remove($tool->name());
                }
            }
            $agents[$name] = $child;
        }

        return $agents;
    }
}
