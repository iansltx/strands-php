<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class ModelInfo
{
    public function __construct(
        public ModelCapabilities $capabilities = new ModelCapabilities(),
        public ModelLimits $limits = new ModelLimits(),
    ) {
    }

    /** Merge partial information in precedence order. A null field inherits its earlier value. */
    public static function merge(?self ...$parts): self
    {
        $capabilities = [];
        $contextWindow = null;
        $maxOutputTokens = null;
        foreach ($parts as $part) {
            if ($part === null) {
                continue;
            }
            foreach (get_object_vars($part->capabilities) as $name => $value) {
                if ($value !== null) {
                    $capabilities[$name] = $value;
                }
            }
            $contextWindow = $part->limits->contextWindow ?? $contextWindow;
            $maxOutputTokens = $part->limits->maxOutputTokens ?? $maxOutputTokens;
        }

        return new self(ModelCapabilities::fromArray($capabilities), new ModelLimits($contextWindow, $maxOutputTokens));
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $capabilities = $data['capabilities'] ?? null;
        $limits = $data['limits'] ?? null;
        $contextWindow = is_array($limits) ? ($limits['contextWindow'] ?? null) : null;
        $maxOutputTokens = is_array($limits) ? ($limits['maxOutputTokens'] ?? null) : null;

        return new self(
            is_array($capabilities) ? ModelCapabilities::fromArray($capabilities) : new ModelCapabilities(),
            new ModelLimits(
                is_int($contextWindow) && $contextWindow > 0 ? $contextWindow : null,
                is_int($maxOutputTokens) && $maxOutputTokens > 0 ? $maxOutputTokens : null,
            ),
        );
    }
}
