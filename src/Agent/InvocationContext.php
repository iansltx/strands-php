<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Messages\StopReason;
use Strands\Models\Usage;

/**
 * A running request's budget and usage. Reuse the handle returned by an invocation to join its request.
 */
final class InvocationContext
{
    private Usage $usage;
    private int $turnsTaken = 0;
    private int $structuredOutputFailures = 0;

    /** @var array<string, ModelUsage> */
    private array $usageByModel = [];

    private function __construct(
        private readonly ?Limits $limits,
        private readonly ?self $parent,
        private readonly bool $auxiliary = false,
    ) {
        $this->usage = new Usage();
    }

    /** @internal */
    public static function resolve(?Limits $limits = null, ?self $parent = null): self
    {
        return $limits === null && $parent !== null ? $parent : new self($limits, $parent);
    }

    /** Auxiliary calls contribute tokens and use a separate turn budget. */
    public static function auxiliary(?self $parent): ?self
    {
        return $parent === null ? null : new self(null, $parent, auxiliary: true);
    }

    public function usage(): Usage
    {
        return $this->usage;
    }

    public function turnsTaken(): int
    {
        return $this->turnsTaken;
    }

    /** @return list<ModelUsage> */
    public function usageByModel(): array
    {
        return array_values($this->usageByModel);
    }

    /** @internal */
    public function recordUsage(Usage $usage, ?string $providerName = null, ?string $modelId = null): void
    {
        if ($usage->isEmpty()) {
            return;
        }

        $key = serialize([$providerName, $modelId]);
        for ($context = $this; $context !== null; $context = $context->parent) {
            $context->usage = $context->usage->plus($usage);
            $previous = $context->usageByModel[$key] ?? null;
            $context->usageByModel[$key] = new ModelUsage(
                $providerName,
                $modelId,
                $previous === null ? $usage : $previous->usage->plus($usage),
            );
        }
    }

    /** @internal */
    public function takeTurn(): ?StopReason
    {
        $reason = $this->reachedLimit();
        if ($reason !== null) {
            return $reason;
        }

        for ($context = $this; $context !== null; $context = $context->limitingParent()) {
            $context->turnsTaken++;
        }

        return null;
    }

    /** @internal */
    public function recordStructuredOutputFailure(): void
    {
        for ($context = $this; $context !== null; $context = $context->limitingParent()) {
            $context->structuredOutputFailures++;
        }
    }

    /** @internal */
    public function hasStructuredOutputAttemptLimit(): bool
    {
        return $this->limits?->structuredOutputAttempts !== null
            || $this->limitingParent()?->hasStructuredOutputAttemptLimit() === true;
    }

    /** @internal */
    public function reachedLimit(): ?StopReason
    {
        return $this->limits?->reachedByUsage($this->turnsTaken, $this->usage, $this->structuredOutputFailures)
            ?? $this->limitingParent()?->reachedLimit();
    }

    /**
     * @internal
     * @return array<string, mixed>
     */
    public function exportState(): array
    {
        return [
            'limits' => $this->limits === null ? null : get_object_vars($this->limits),
            'turns' => $this->turnsTaken,
            'structuredOutputFailures' => $this->structuredOutputFailures,
            'models' => array_map(static fn (ModelUsage $entry): array => [
                'provider' => $entry->providerName,
                'model' => $entry->modelId,
                'usage' => $entry->usage->toArray(),
            ], $this->usageByModel()),
            'parent' => $this->parent?->exportState(),
            'auxiliary' => $this->auxiliary,
        ];
    }

    /**
     * @internal
     * @param array<string, mixed> $data
     */
    public static function restoreState(array $data): self
    {
        $parent = is_array($data['parent'] ?? null) ? self::restoreState($data['parent']) : null;
        $context = new self(self::restoreLimits($data['limits'] ?? null), $parent, ($data['auxiliary'] ?? false) === true);
        $context->turnsTaken = self::counter($data['turns'] ?? null) ?? 0;
        $context->structuredOutputFailures = self::counter($data['structuredOutputFailures'] ?? null) ?? 0;
        $models = $data['models'] ?? [];
        if (!is_array($models)) {
            throw new \InvalidArgumentException('Invalid invocation model usage.');
        }
        foreach ($models as $entry) {
            if (!is_array($entry) || !is_array($entry['usage'] ?? null)) {
                throw new \InvalidArgumentException('Invalid invocation model usage entry.');
            }
            $provider = $entry['provider'] ?? null;
            $model = $entry['model'] ?? null;
            if (($provider !== null && !is_string($provider)) || ($model !== null && !is_string($model))) {
                throw new \InvalidArgumentException('Invalid invocation model identity.');
            }
            // The saved parent already accounts for the child's usage.
            $usage = Usage::fromArray($entry['usage']);
            $context->usageByModel[serialize([$provider, $model])] = new ModelUsage($provider, $model, $usage);
            $context->usage = $context->usage->plus($usage);
        }

        return $context;
    }

    /** @internal */
    public static function restoreLimits(mixed $data): ?Limits
    {
        if ($data === null) {
            return null;
        }
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Invalid invocation limits.');
        }

        return new Limits(
            turns: self::counter($data['turns'] ?? null),
            outputTokens: self::counter($data['outputTokens'] ?? null),
            totalTokens: self::counter($data['totalTokens'] ?? null),
            structuredOutputAttempts: self::counter($data['structuredOutputAttempts'] ?? null),
        );
    }

    private static function counter(mixed $value): ?int
    {
        if ($value !== null && (!is_int($value) || $value < 0)) {
            throw new \InvalidArgumentException('Invalid invocation counter.');
        }

        return $value;
    }

    private function limitingParent(): ?self
    {
        return $this->auxiliary ? null : $this->parent;
    }
}
