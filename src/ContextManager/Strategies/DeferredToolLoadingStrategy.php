<?php

declare(strict_types=1);

namespace Strands\ContextManager\Strategies;

use Generator;
use Strands\Agent\Agent;
use Strands\ContextManager\AgentAwareStrategy;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\ContextStrategy;
use Strands\ContextManager\RetrievalTool;
use Strands\ContextManager\Stash;
use Strands\Exceptions\ToolException;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolReferenceBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Middleware\ExecuteToolContext;
use Strands\Middleware\MiddlewareStages;
use Strands\Models\Model;
use Strands\Models\ModelMetadata;
use Strands\Models\StreamOptions;
use Strands\Models\ToolReferences;
use Strands\Support\Json;
use Strands\Tools\FunctionTool;
use Strands\Tools\StructuredOutputTool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;

final class DeferredToolLoadingStrategy implements ContextStrategy, AgentAwareStrategy
{
    private const array PROTECTED_TOOLS = [
        ToolReferences::LOADER, RetrievalTool::NAME, StructuredOutputTool::NAME, 'retrieve_offloaded_content', 'skills',
    ];

    private const array SCHEMA_ANNOTATIONS = [
        '$schema' => true, 'type' => true, 'title' => true, 'description' => true,
        'properties' => true, 'required' => true, 'additionalProperties' => true,
    ];

    /** @var list<string> */
    private readonly array $included;

    /** @var list<string> */
    private readonly array $excluded;

    private readonly int|float|null $schemaLimit;

    /** @var \WeakMap<Agent, list<string>> */
    private readonly \WeakMap $lastDeferred;

    private readonly FunctionTool $loader;

    /** @param 'toolSpecs'|list<string> $target */
    public function __construct(
        private readonly string|array $target = 'toolSpecs',
        private readonly ?int $toolCount = null,
        int|string|null $schemaTokens = null,
    ) {
        if ($toolCount !== null && $toolCount < 1) {
            throw new \InvalidArgumentException('toolCount must be a whole count above zero.');
        }
        $this->schemaLimit = self::schemaLimit($schemaTokens);
        [$this->included, $this->excluded] = self::parseTarget($this->target);
        $this->lastDeferred = new \WeakMap();
        $this->loader = new FunctionTool(
            ToolReferences::LOADER,
            'Load tools whose parameters are not shown yet, so you can call them. Load every tool you need in one call.',
            [
                'type' => 'object',
                'properties' => ['names' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1]],
                'required' => ['names'],
            ],
            $this->load(...),
        );
    }

    public function when(?int $toolCount = null, int|string|null $schemaTokens = null): self
    {
        return new self($this->target, $toolCount, $schemaTokens);
    }

    public function name(): string
    {
        return 'offload:defer';
    }

    public function apply(ContextState $context): bool
    {
        return false;
    }

    /** @internal */
    public function loader(): FunctionTool
    {
        return $this->loader;
    }

    public function init(Agent $agent, ?Stash $stash): void
    {
        $agent->addMiddleware(MiddlewareStages::executeTool(), $this->guardUnloaded(...));
    }

    /** @internal */
    public function callTools(Agent $agent, Model $model, StreamOptions $options, bool $record = false): StreamOptions
    {
        $deferred = [];
        $tools = $options->toolSpecs;
        $hasLoader = in_array(ToolReferences::LOADER, array_column($tools, 'name'), true)
            && $agent->toolRegistry()->get(ToolReferences::LOADER) === $this->loader;
        if ($hasLoader && in_array($model->modelInfo()->capabilities->deferredToolLoading, ['stubs', 'native'], true)) {
            $candidates = $this->candidates($agent, $tools);
            if ($this->conditionsMet($model, $tools, $candidates)) {
                $deferred = array_column($candidates, 'name');
            }
        }
        if ($record) {
            $this->lastDeferred[$agent] = $deferred;
        }
        if ($deferred === [] && $hasLoader) {
            $tools = array_values(array_filter($tools, static fn (ToolSpec $spec): bool => $spec->name !== ToolReferences::LOADER));
        }

        return $options->withTools($tools, $options->toolChoice, $deferred);
    }

    /**
     * @param list<ToolSpec> $tools
     * @return list<ToolSpec>
     */
    private function candidates(Agent $agent, array $tools): array
    {
        $manager = $agent->backgroundTaskToolName();
        return array_values(array_filter($tools, function (ToolSpec $spec) use ($agent, $manager): bool {
            if (
                $spec->name === $manager || in_array($spec->name, self::PROTECTED_TOOLS, true)
                || in_array($spec->name, $this->excluded, true)
                || ($this->included !== [] && !in_array($spec->name, $this->included, true))
            ) {
                return false;
            }
            // Background task middleware adds an execution flag even to parameterless tools.
            $schema = $agent->toolRegistry()->get($spec->name)?->spec()->inputSchema ?? $spec->inputSchema;
            $schema = is_array($schema['json'] ?? null) ? $schema['json'] : $schema;
            return !empty($schema['properties']) || !empty($schema['required'])
                || is_array($schema['additionalProperties'] ?? null) || is_object($schema['additionalProperties'] ?? null)
                || array_diff_key($schema, self::SCHEMA_ANNOTATIONS) !== [];
        }));
    }

    /**
     * @param list<ToolSpec> $tools
     * @param list<ToolSpec> $candidates
     */
    private function conditionsMet(Model $model, array $tools, array $candidates): bool
    {
        $count = count(array_filter($tools, static fn (ToolSpec $tool): bool => $tool->name !== StructuredOutputTool::NAME));
        if ($this->toolCount !== null && $count >= $this->toolCount) {
            return true;
        }
        if ($this->schemaLimit === null) {
            return $this->toolCount === null;
        }
        $limit = is_float($this->schemaLimit)
            ? ceil($this->schemaLimit * ($model->contextWindowLimit() ?? ModelMetadata::DEFAULT_CONTEXT_WINDOW_LIMIT) / 100)
            : $this->schemaLimit;
        $tokens = 0;
        foreach ($candidates as $spec) {
            $tokens += (int) ceil(strlen(Json::encode($spec->inputSchema)) / 2);
        }

        return $tokens >= $limit;
    }

    /**
     * @param array<string, mixed> $input
     * @return list<ToolReferenceBlock>
     */
    private function load(array $input, ToolContext $context): array
    {
        $agent = $context->agent;
        if (!$agent instanceof Agent) {
            throw new ToolException('Deferred tool loading requires a message agent.');
        }
        $names = $input['names'] ?? null;
        $names = is_array($names) ? array_unique(array_filter($names, is_string(...))) : [];
        $deferred = $this->lastDeferred[$agent] ?? array_column($this->candidates($agent, $agent->toolRegistry()->specs()), 'name');
        $missing = $shown = $result = [];
        foreach ($names as $name) {
            if (in_array($name, $deferred, true)) {
                $result[] = new ToolReferenceBlock($name);
            } elseif ($agent->toolRegistry()->get($name) === null) {
                $missing[] = $name;
            } else {
                $shown[] = $name;
            }
        }
        if ($missing !== [] || $shown !== [] || $result === []) {
            $reasons = [];
            if ($missing !== []) {
                $reasons[] = 'unknown tools: ' . implode(', ', $missing);
            }
            if ($shown !== []) {
                $reasons[] = 'already shown in full: ' . implode(', ', $shown);
            }
            throw new ToolException('Nothing loaded. Load only deferred tools. ' . implode('. ', $reasons));
        }

        return $result;
    }

    /**
     * @param callable(ExecuteToolContext): Generator<int, object, mixed, ToolResultBlock> $next
     * @return Generator<int, object, mixed, ToolResultBlock>
     */
    private function guardUnloaded(ExecuteToolContext $context, callable $next): Generator
    {
        $agent = $context->agent;
        $name = $context->toolUse->name;
        $deferred = $this->lastDeferred[$agent] ?? $this->callTools(
            $agent,
            $agent->model(),
            new StreamOptions(toolSpecs: $agent->toolRegistry()->specs()),
        )->deferredTools;
        if ($context->tool === null || !in_array($name, $deferred, true) || self::isLoaded($agent, $name)) {
            return yield from $next($context);
        }

        return new ToolResultBlock($context->toolUse->toolUseId, 'error', [
            new TextBlock("Not run: {$name} was called before its parameters were loaded. They are loaded now; call it again."),
            new ToolReferenceBlock($name),
        ]);
    }

    private static function isLoaded(Agent $agent, string $name): bool
    {
        foreach ($agent->messages() as $message) {
            foreach ($message->content as $block) {
                if (!$block instanceof ToolResultBlock) {
                    continue;
                }
                $loaded = array_any($block->content, static fn (mixed $item): bool => $item instanceof ToolReferenceBlock && $item->name === $name);
                if ($loaded) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param string|array<mixed> $target
     * @return array{list<string>, list<string>}
     */
    private static function parseTarget(string|array $target): array
    {
        if ($target === 'toolSpecs') {
            return [[], []];
        }
        if (!is_array($target) || $target === []) {
            throw new \InvalidArgumentException('Deferred tool targets require toolSpecs or a list of tool names.');
        }
        $include = $exclude = [];
        foreach ($target as $item) {
            if (!is_string($item)) {
                throw new \InvalidArgumentException('Deferred tool targets must contain strings.');
            }
            $negated = str_starts_with($item, '!');
            $name = preg_replace('/^tool::/', '', $negated ? substr($item, 1) : $item);
            if ($name === null || $name === '' || $name === 'toolSpecs') {
                throw new \InvalidArgumentException('Each deferred tool target must name a tool.');
            }
            if ($negated) {
                $exclude[] = $name;
            } else {
                $include[] = $name;
            }
        }
        if ($include !== [] && array_diff($include, $exclude) === []) {
            throw new \InvalidArgumentException('The target excludes all included tools.');
        }

        return [$include, $exclude];
    }

    private static function schemaLimit(int|string|null $value): int|float|null
    {
        if ($value === null || (is_int($value) && $value >= 1)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^(\d+(?:\.\d+)?)%$/D', $value, $match) === 1) {
            $percent = (float) $match[1];
            if ($percent > 0 && $percent < 100) {
                return $percent;
            }
        }
        throw new \InvalidArgumentException('schemaTokens must be a positive token count or a percentage below 100%.');
    }
}
