<?php

declare(strict_types=1);

namespace Strands\Models\Routing;

use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\StreamOptions;

/**
 * Routes each invocation among candidate models.
 *
 * The selected model is kept for later model calls that share an invocation id,
 * including a tool cycle. A new invocation id selects again. A failed call asks
 * the strategy for another candidate. Events already yielded by the failed call
 * stay in the stream, then the replacement model's events follow.
 */
final class ModelRouter extends Model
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

    private ?string $invocationId = null;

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
        parent::__construct([
            "modelId" => $this->defaultModel()->modelId() ?? "model-router",
        ]);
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
        $this->syncInvocation($options?->invocationId);
        if ($this->selectedModel instanceof Model) {
            return;
        }
        [$candidate, $model] = $this->open($messages, $options);
        $this->selected = $candidate;
        $this->selectedModel = $model;
        $this->switchedTo = [spl_object_id($candidate) => true];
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
            $context = $this->context($messages, $options);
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
     * @param list<Message> $messages
     * @return array{RoutingCandidate, Model}
     */
    private function open(array $messages, ?StreamOptions $options): array
    {
        $context = $this->context($messages, $options);
        $candidate = $this->validated($this->strategy->select($context), $context);
        if (!$candidate instanceof RoutingCandidate) {
            return [$this->candidates[0], $this->defaultModel()];
        }

        return [$candidate, $this->resolve($candidate, $context)];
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

    /** @param list<Message> $messages */
    private function context(array $messages, ?StreamOptions $options): RoutingContext
    {
        $systemPrompt = $options?->systemPrompt;
        if (is_array($systemPrompt)) {
            $systemPrompt = array_values($systemPrompt);
        }

        return new RoutingContext(
            messages: array_values($messages),
            systemPrompt: $systemPrompt,
            toolSpecs: $options === null ? [] : array_values($options->toolSpecs),
            candidates: $this->candidates,
            attempts: $this->attempts,
        );
    }

    private function syncInvocation(?string $invocationId): void
    {
        if ($invocationId === null || $invocationId !== $this->invocationId) {
            $this->invocationId = $invocationId;
            $this->selected = null;
            $this->selectedModel = null;
            $this->attempts = [];
            $this->switchedTo = [];
            $this->switches = 0;
        }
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
