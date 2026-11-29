<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Amp\Future;
use Closure;
use Generator;
use Strands\Agent\Agent;
use Strands\Agent\AgentResult;
use Strands\Interrupt\InterruptException;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\MultiAgent\Spec\AgentSpec;
use Strands\MultiAgent\Spec\AgentSpecResolver;
use Strands\MultiAgent\Spec\Choice;
use Strands\MultiAgent\Spec\DefaultAgentBuilder;
use Strands\MultiAgent\Spec\Fixed;
use Strands\MultiAgent\Spec\Inherit;
use Strands\MultiAgent\Spec\Open;
use Strands\MultiAgent\Spec\Option;
use Strands\MultiAgent\Spec\Preset;
use Strands\Tools\ChildAgentToolRunner;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolName;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

/** Delegates a single task to a child constructed from model-selectable authority axes. */
final readonly class Subagent implements Tool
{
    public const int DEFAULT_MAX_DEPTH = 2;
    public const string DESCRIPTION = 'Delegate a self-contained task to a subagent that runs in its own context and '
        . 'returns a final report. Reach for this when a subtask would otherwise flood your context with '
        . 'intermediate work and you only need its conclusion.';
    private const string DEPTH_KEY = 'strands.subagent_depth';
    private const array CONTEXT_MODES = ['none', 'all', 'no_tools'];

    /**
     * @param Fixed<string>|Choice<string> $context
     * @param Closure(AgentSpec<mixed, mixed, mixed>): (Agent|Future<Agent>)|null $builder
     */
    private function __construct(
        private ToolSpec $toolSpec,
        private AgentSpecResolver $resolver,
        private Fixed|Choice $context,
        private int $maxDepth,
        private ?Closure $builder,
    ) {
    }

    public static function generalist(): Preset
    {
        return new Preset(
            instructions: 'You are a general-purpose subagent handling a focused subtask on behalf of a parent agent. '
            . 'You cannot ask follow-up questions, so work from the task as given, make reasonable assumptions where '
            . 'it is underspecified, and see it through to a verified result. Return a self-contained answer with '
            . 'what you did, what you found, and anything the parent needs to act on. Put the substance in your final message.',
            description: 'a general-purpose agent for a focused subtask that runs in its own context',
        );
    }

    /**
     * @param null|callable(AgentSpec<mixed, mixed, mixed>): (Agent|Future<Agent>) $builder
     * @param array<string, Preset>|null $presets
     * @param Open|Choice<mixed>|Fixed<mixed>|null $instructions
     * @param Choice<mixed>|Fixed<mixed>|Inherit|null $tools
     * @param Inherit|Choice<mixed>|Fixed<mixed>|null $model
     * @param Fixed<string>|Choice<string>|null $context
     */
    public static function create(
        ?callable $builder = null,
        ?array $presets = null,
        ?string $defaultPreset = null,
        Open|Choice|Fixed|null $instructions = null,
        Choice|Fixed|Inherit|null $tools = null,
        Inherit|Choice|Fixed|null $model = null,
        Fixed|Choice|null $context = null,
        int $maxDepth = self::DEFAULT_MAX_DEPTH,
        string $name = 'subagent',
        string $description = self::DESCRIPTION,
    ): self {
        ToolName::assertValid($name);
        if ($description === '' || $maxDepth < 1) {
            throw new \InvalidArgumentException('A subagent requires a description and a positive maximum depth.');
        }

        $presets ??= ['generalist' => self::generalist()];
        $resolver = new AgentSpecResolver(
            $instructions ?? new Open(),
            $presets,
            $defaultPreset ?? array_key_first($presets),
            $tools,
            $model,
        );
        $properties = [
            'task' => [
                'type' => 'string',
                'description' => 'A self-contained task with all the context the subagent needs. It cannot ask follow-up questions.',
            ],
            ...$resolver->toSchemaProperties(),
        ];
        $context ??= new Fixed('none');
        if ($context instanceof Choice) {
            $choices = $context->normalized();
            $values = array_map(static fn (Option $option): mixed => $option->value, $choices);
            if (
                $choices === [] || $context->multiple || !array_all(
                    $values,
                    static fn (mixed $value): bool => in_array($value, self::CONTEXT_MODES, true),
                )
            ) {
                throw new \InvalidArgumentException('Subagent context choices must be none, all, or no_tools.');
            }
            $properties['context'] = [
                'type' => 'string',
                'enum' => array_map(static fn (Option $option): string => $option->name, $choices),
                'description' => 'Share no parent history, all parent messages, or parent text turns without tools.',
            ];
            if (array_any($values, static fn (mixed $value): bool => $value !== 'none')) {
                $properties['last_messages'] = [
                    'type' => 'integer',
                    'description' => 'Limit context sharing to the last N messages.',
                ];
            }
        } elseif ($context->value !== null && !in_array($context->value, self::CONTEXT_MODES, true)) {
            throw new \InvalidArgumentException('Subagent context must be none, all, or no_tools.');
        }

        return new self(
            new ToolSpec($name, $description, ['type' => 'object', 'properties' => $properties, 'required' => ['task']]),
            $resolver,
            $context,
            $maxDepth,
            $builder === null ? null : Closure::fromCallable($builder),
        );
    }

    public function name(): string
    {
        return $this->toolSpec->name;
    }

    public function description(): string
    {
        return $this->toolSpec->description;
    }

    public function spec(): ToolSpec
    {
        return $this->toolSpec;
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        $runner = new ChildAgentToolRunner($context, 'v1:subagent');
        $input = $context->toolUse->input;
        $input = is_array($input) ? $input : [];
        $task = $input['task'] ?? null;
        if (!is_string($task) || trim($task) === '') {
            return $runner->failed("Missing required parameter 'task'. Describe the task to delegate.");
        }

        $parent = $context->agent;
        $inheritedDepth = $parent->appState->get(self::DEPTH_KEY);
        $depth = is_int($inheritedDepth) ? min($this->maxDepth, $inheritedDepth) : $this->maxDepth;
        $resuming = $runner->isResuming();
        if ($depth < 1 && !$resuming) {
            return $runner->failed(sprintf('Delegation depth limit reached (%d levels). Complete this task yourself.', $this->maxDepth));
        }

        try {
            [$spec] = $this->resolver->resolve([array_replace($input, ['name' => $this->name()])]);
            $child = $this->builder === null ? DefaultAgentBuilder::build($spec, $parent) : ($this->builder)($spec);
            if ($child instanceof Future) {
                $child = $child->await();
            }
            if ($child === $parent || $child->isInvoking()) {
                return $runner->failed('The delegated agent is already processing a request.');
            }
            if (!$resuming) {
                $child->appState->set(self::DEPTH_KEY, $depth - 1);
                $last = $input['last_messages'] ?? null;
                $task = SubagentContext::prepare(
                    $parent,
                    $child,
                    $task,
                    $this->contextMode($input['context'] ?? null),
                    is_int($last) && $last > 0 ? $last : null,
                );
            }

            return yield from $runner->run(
                $child,
                $task,
                static fn (AgentResult $result): array => [new TextBlock($result->text())],
                propagateInvocationState: false,
            );
        } catch (InterruptException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            return $runner->failed('Subagent error: ' . $exception->getMessage());
        }
    }

    private function contextMode(mixed $selection): string
    {
        if ($this->context instanceof Fixed) {
            return $this->context->value ?? 'none';
        }
        foreach ($this->context->normalized() as $option) {
            if ($selection === $option->name && is_string($option->value)) {
                return $option->value;
            }
        }

        return 'none';
    }
}
