<?php

declare(strict_types=1);

namespace Strands\Models\Routing;

use Strands\Agent\Agent;
use Strands\Agent\StateStore;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Middleware\InvokeModelContext;
use Strands\Middleware\MiddlewareStages;
use Strands\Models\Model;
use Strands\Models\ModelInfo;
use Strands\Models\StreamOptions;
use Strands\Plugins\ModelDecorator;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;
use Strands\Tools\ToolSpec;

/**
 * Routes each invocation among candidate models.
 *
 * The selected model is kept for later model calls that share an invocation, including a
 * tool cycle. A new invocation selects again. A failed call asks the strategy for another
 * candidate. Events already yielded by the failed call stay in the stream, then the
 * replacement model's events follow.
 *
 * The router is also a {@see Plugin}: pass it in `plugins` (or call
 * {@see attachTo()} after construction) to register the selection middleware on the
 * agent's `invokeModel` stage, which is where upstream registers it. Input handlers run in
 * registration order, so registering the router before the capability middleware lets later
 * handlers (the agentic `<context-status>` block) report the routed model's context window.
 *
 * PHP differs from upstream in one structural way: upstream swaps the selected model onto
 * the stage context and drives failover from an `AfterModelCallEvent` hook, while this port
 * keeps the router in the call chain and fails over inside {@see stream()}. The selection
 * middleware therefore selects before any later input handler runs and leaves the router on
 * the context — the router already delegates `modelId()`, config, context window, structured
 * output, and token counts to the active model, and it is what preserves the already-yielded
 * events and the switch cap when a candidate fails mid-stream.
 */
final class ModelRouter extends Model implements Plugin, RuntimePlugin
{
    /** @var list<RoutingCandidate> */
    private array $candidates;

    private RoutingStrategy $strategy;

    private ?int $maxSwitches;

    private ?RoutingCandidate $selected = null;

    private ?Model $selectedModel = null;

    /** @var list<RoutingAttempt> */
    private array $attempts = [];

    /** @var array<int, true> */
    private array $switchedTo = [];

    private int $switches = 0;

    /**
     * The invocation the current selection belongs to.
     *
     * The selection middleware scopes state by the stage's invocation-state store (one per
     * invocation, compared by identity), a direct call scopes it by the invocation id on
     * {@see StreamOptions}, and a direct call without an id (null) selects again every time.
     * Holding the store keeps it from being freed and its id recycled while it is in scope.
     */
    private StateStore|string|null $scope = null;

    /** @var \WeakMap<Agent, true> Agents this router is already attached to. */
    private \WeakMap $attachedTo;

    /**
     * @param list<Model|RoutingCandidate> $models
     */
    public function __construct(
        array $models,
        ?RoutingStrategy $strategy = null,
        ?int $maxSwitches = null,
    ) {
        if ($maxSwitches !== null && $maxSwitches < 0) {
            throw new \InvalidArgumentException(
                "maxSwitches must be zero or greater",
            );
        }
        $this->candidates = $this->normalize($models);
        $this->rejectStateful($this->candidates);
        $this->rejectDuplicates($this->candidates);
        $this->strategy = $strategy ?? new FallbackStrategy();
        $this->maxSwitches = $maxSwitches;
        $this->attachedTo = new \WeakMap();
        parent::__construct([
            "modelId" => $this->defaultModel()->modelId() ?? "model-router",
        ]);
    }

    public function name(): string
    {
        return 'strands:model-router';
    }

    /** The router routes calls itself; it never wraps another model. */
    public function decorateModel(Model $model): Model
    {
        return $model;
    }

    /** Plugin entry point: register the selection middleware on the agent's invokeModel stage. */
    public function initialize(Agent $agent): void
    {
        $this->attachTo($agent);
    }

    /**
     * Register the selection middleware for an agent that runs this router as its model.
     *
     * Idempotent per agent. Registering it is optional: an unattached router still selects in
     * {@see prepareModelCall()}, which the agent calls on the model before the call.
     *
     * @throws \InvalidArgumentException When the agent does not run this router (directly or
     *   through a {@see ModelDecorator}), since the stage context would then be routed away
     *   from the model the agent actually invokes.
     */
    public function attachTo(Agent $agent): void
    {
        if (isset($this->attachedTo[$agent])) {
            return;
        }

        if (!$this->routes($agent->model())) {
            throw new \InvalidArgumentException(
                'ModelRouter must be the agent model, directly or wrapped in a ModelDecorator,'
                . ' to register its selection middleware',
            );
        }

        $this->attachedTo[$agent] = true;
        $agent->addMiddleware(
            MiddlewareStages::invokeModel()->input(),
            $this->selectionMiddleware(),
        );
    }

    /**
     * The `InvokeModelStage::input()` handler that applies this router's selection for the
     * call, before any later input handler and before the terminal (upstream
     * `_selection_middleware`).
     *
     * The selection is idempotent within an invocation, so the terminal's `prepareModelCall()`
     * and every model call of a tool cycle keep the same candidate.
     *
     * @return callable(mixed): mixed
     */
    public function selectionMiddleware(): callable
    {
        return function (mixed $context): mixed {
            if (!$context instanceof InvokeModelContext) {
                throw new \TypeError(sprintf(
                    'ModelRouter selection middleware must receive an InvokeModelContext, got %s.',
                    get_debug_type($context),
                ));
            }

            $this->selectForCall(
                $context->invocationState,
                $this->context($context->messages, $context->systemPrompt, $context->toolSpecs, $context->invocationContext, $context->agent->currentCancellationSignal()),
            );

            return $context;
        };
    }

    /** @return list<RoutingCandidate> */
    public function candidates(): array
    {
        return $this->candidates;
    }

    public function defaultModel(): Model
    {
        $model = $this->candidates[0]->model;
        if ($model instanceof self) {
            return $model->defaultModel();
        }

        return $model;
    }

    public function modelId(): ?string
    {
        return $this->activeModel()->modelId();
    }

    public function usesBedrock(): bool
    {
        return array_all($this->candidates, static fn (RoutingCandidate $candidate): bool => $candidate->model->usesBedrock());
    }

    public function providerName(): ?string
    {
        return $this->activeModel()->providerName();
    }

    public function modelInfo(): ModelInfo
    {
        return $this->activeModel()->modelInfo();
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->activeModel()->getConfig();
    }

    public function contextWindowLimit(): ?int
    {
        return $this->activeModel()->contextWindowLimit();
    }

    public function supportsStructuredOutput(): bool
    {
        return $this->activeModel()->supportsStructuredOutput();
    }

    public function negotiatesStructuredOutput(): bool
    {
        return $this->activeModel()->negotiatesStructuredOutput();
    }

    /** @param list<Message> $messages */
    public function countTokens(
        array $messages,
        ?StreamOptions $options = null,
    ): int {
        return $this->activeModel()->countTokens($messages, $options);
    }

    /** @param list<Message> $messages */
    public function prepareModelCall(
        array $messages,
        ?StreamOptions $options = null,
    ): void {
        // The stage context carries no invocation id, so once the selection middleware has
        // scoped this router by the invocation state, that scope wins: re-reading the id here
        // would discard the selection the middleware just made.
        $scope = $this->scope instanceof StateStore ? $this->scope : $options?->invocationId;
        $this->selectForCall(
            $scope,
            $this->context(
                $messages,
                $options?->systemPrompt,
                $options === null ? [] : $options->toolSpecs,
                $options?->invocationContext,
                $options?->cancellationSignal,
            ),
        );
    }

    /**
     * @param list<Message> $messages
     * @return iterable<\Strands\Models\ModelStreamEvent>
     */
    public function stream(
        array $messages,
        ?StreamOptions $options = null,
    ): iterable {
        $this->prepareModelCall($messages, $options);

        while (true) {
            $model = $this->selectedModel;
            $candidate = $this->selected;
            if (!$model instanceof Model || !$candidate instanceof RoutingCandidate) {
                throw new \LogicException("Model router has no selected model.");
            }
            try {
                yield from $model->stream($messages, $options);
                $this->attempts[] = new RoutingAttempt($candidate);
                $this->switchedTo = [spl_object_id($candidate) => true];

                return;
            } catch (\Throwable $exception) {
                $this->attempts[] = new RoutingAttempt($candidate, $exception);
                if (
                    $this->maxSwitches !== null &&
                    $this->switches >= $this->maxSwitches
                ) {
                    throw $exception;
                }
                if (!$this->advance($messages, $options)) {
                    throw $exception;
                }
            }
        }
    }

    /** @param list<Message> $messages */
    private function advance(array $messages, ?StreamOptions $options): bool
    {
        while (true) {
            $context = $this->context(
                $messages,
                $options?->systemPrompt,
                $options === null ? [] : $options->toolSpecs,
                $options?->invocationContext,
                $options?->cancellationSignal,
            );
            try {
                $candidate = $this->validated(
                    $this->strategy->select($context),
                    $context,
                );
            } catch (\Throwable) {
                return false;
            }
            if (!$candidate instanceof RoutingCandidate) {
                return false;
            }
            if (isset($this->switchedTo[spl_object_id($candidate)])) {
                return false;
            }
            try {
                $model = $this->resolve($candidate, $context);
            } catch (\Throwable $exception) {
                $this->attempts[] = new RoutingAttempt($candidate, $exception);
                $this->switchedTo[spl_object_id($candidate)] = true;
                continue;
            }
            $this->selected = $candidate;
            $this->selectedModel = $model;
            $this->switchedTo[spl_object_id($candidate)] = true;
            $this->switches++;

            return true;
        }
    }

    /**
     * @return array{RoutingCandidate, Model}
     */
    private function open(RoutingContext $context): array
    {
        $candidate = $this->validated($this->strategy->select($context), $context);
        if (!$candidate instanceof RoutingCandidate) {
            return [$this->candidates[0], $this->defaultModel()];
        }

        return [$candidate, $this->resolve($candidate, $context)];
    }

    /**
     * Select for a call that belongs to `$scope`, once per scope.
     *
     * @param StateStore|string|null $scope The invocation state store (middleware path), the
     *   invocation id (direct call), or null (a direct call with no id, which selects again).
     */
    private function selectForCall(StateStore|string|null $scope, RoutingContext $context): void
    {
        $this->syncScope($scope);
        if ($this->selectedModel instanceof Model) {
            return;
        }

        [$candidate, $model] = $this->open($context);
        $this->selected = $candidate;
        $this->selectedModel = $model;
        $this->switchedTo = [spl_object_id($candidate) => true];
    }

    private function resolve(RoutingCandidate $candidate, RoutingContext $context): Model
    {
        $model = $candidate->model;
        if ($model instanceof self) {
            return $model->selectNested($context);
        }

        return $model;
    }

    public function selectNested(RoutingContext $context): Model
    {
        $nested = new RoutingContext(
            messages: $context->messages,
            systemPrompt: $context->systemPrompt,
            toolSpecs: $context->toolSpecs,
            candidates: $this->candidates,
            attempts: [],
            invocationContext: $context->invocationContext,
            cancellationSignal: $context->cancellationSignal,
        );
        $candidate = $this->validated($this->strategy->select($nested), $nested);
        if (!$candidate instanceof RoutingCandidate) {
            return $this->defaultModel();
        }

        return $this->resolve($candidate, $nested);
    }

    private function validated(
        ?RoutingCandidate $candidate,
        RoutingContext $context,
    ): ?RoutingCandidate {
        if (!$candidate instanceof RoutingCandidate) {
            return null;
        }
        foreach ($context->candidates as $configured) {
            if ($candidate === $configured) {
                return $candidate;
            }
        }

        throw new \InvalidArgumentException(
            "strategy select must return a candidate from context.candidates",
        );
    }

    /**
     * @param list<Message> $messages
     * @param string|list<ContentBlock>|null $systemPrompt
     * @param list<ToolSpec> $toolSpecs
     */
    private function context(
        array $messages,
        string|array|null $systemPrompt,
        array $toolSpecs,
        ?\Strands\Agent\InvocationContext $invocationContext = null,
        ?\Strands\Agent\CancellationSignal $cancellationSignal = null,
    ): RoutingContext {
        if (is_array($systemPrompt)) {
            $systemPrompt = array_values($systemPrompt);
        }

        return new RoutingContext(
            messages: array_values($messages),
            systemPrompt: $systemPrompt,
            toolSpecs: array_values($toolSpecs),
            candidates: $this->candidates,
            attempts: $this->attempts,
            invocationContext: $invocationContext,
            cancellationSignal: $cancellationSignal,
        );
    }

    /**
     * Drop the per-invocation selection when the scope changes.
     *
     * A null scope (a direct call with no invocation id) always selects again, matching the
     * pre-middleware behavior.
     */
    private function syncScope(StateStore|string|null $scope): void
    {
        if ($scope !== null && $scope === $this->scope) {
            return;
        }

        $this->scope = $scope;
        $this->selected = null;
        $this->selectedModel = null;
        $this->attempts = [];
        $this->switchedTo = [];
        $this->switches = 0;
    }

    /** Whether `$model` is this router, or a decorator wrapping it. */
    private function routes(Model $model): bool
    {
        while ($model instanceof ModelDecorator) {
            $model = $model->innerModel();
        }

        return $model === $this;
    }

    private function activeModel(): Model
    {
        return $this->selectedModel ?? $this->defaultModel();
    }

    /**
     * @param list<mixed> $models
     * @return list<RoutingCandidate>
     */
    private function normalize(array $models): array
    {
        if ($models === []) {
            throw new \InvalidArgumentException(
                "ModelRouter requires at least one candidate model",
            );
        }
        $candidates = [];
        foreach ($models as $item) {
            if ($item instanceof RoutingCandidate) {
                $candidates[] = $item;
                continue;
            }
            if ($item instanceof Model) {
                $candidates[] = new RoutingCandidate($item);
                continue;
            }
            throw new \TypeError("candidate must be a Model or RoutingCandidate");
        }

        return $candidates;
    }

    /** @param list<RoutingCandidate> $candidates */
    private function rejectStateful(array $candidates): void
    {
        foreach ($candidates as $candidate) {
            foreach ($this->reachable($candidate->model) as $model) {
                if ($model->isStateful()) {
                    $label = $candidate->name ?? $model->modelId() ?? $model::class;
                    throw new \InvalidArgumentException(
                        "candidate=<" . $label . "> is stateful; routing among stateful models is not supported",
                    );
                }
            }
        }
    }

    /** @param list<RoutingCandidate> $candidates */
    private function rejectDuplicates(array $candidates): void
    {
        $seenCandidates = [];
        $seenModels = [];
        $seenNames = [];
        foreach ($candidates as $candidate) {
            $candidateId = spl_object_id($candidate);
            if (isset($seenCandidates[$candidateId])) {
                throw new \InvalidArgumentException(
                    "duplicate RoutingCandidate instance",
                );
            }
            $seenCandidates[$candidateId] = true;
            foreach ($this->reachable($candidate->model) as $model) {
                $modelId = spl_object_id($model);
                if (isset($seenModels[$modelId])) {
                    $label = $candidate->name ?? $model->modelId() ?? $model::class;
                    throw new \InvalidArgumentException(
                        "candidate=<" .
                            $label .
                            "> repeats a model already routed to",
                    );
                }
                $seenModels[$modelId] = true;
            }
            if ($candidate->name === null) {
                continue;
            }
            if (isset($seenNames[$candidate->name])) {
                throw new \InvalidArgumentException(
                    "duplicate candidate name=<" . $candidate->name . ">",
                );
            }
            $seenNames[$candidate->name] = true;
        }
    }

    /** @return list<Model> */
    private function reachable(Model $model): array
    {
        if ($model instanceof self) {
            $found = [];
            foreach ($model->candidates() as $candidate) {
                foreach ($this->reachable($candidate->model) as $inner) {
                    $found[] = $inner;
                }
            }

            return $found;
        }

        return [$model];
    }
}
