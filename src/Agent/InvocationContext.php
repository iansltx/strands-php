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
    public function reachedLimit(): ?StopReason
    {
        return $this->limits?->reachedByUsage($this->turnsTaken, $this->usage, $this->structuredOutputFailures)
            ?? $this->limitingParent()?->reachedLimit();
    }

    private function limitingParent(): ?self
    {
        return $this->auxiliary ? null : $this->parent;
    }
}
