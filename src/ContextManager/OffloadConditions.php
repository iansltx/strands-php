<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use Strands\Models\Model;
use Strands\Models\ModelMetadata;

/**
 * Configure when a strategy runs, its minimum content size, and the newest matches to keep.
 * Percent strings are relative to the context window for size and utilization and to the
 * number of matching messages for preservation. Threshold and utilization are legacy aliases.
 */
final readonly class OffloadConditions
{
    public ?int $threshold;

    public ?float $utilization;

    private ?float $thresholdShare;

    private ?int $utilizationTokens;

    private float $preservedMatches;

    public function __construct(
        ?int $threshold = null,
        ?float $utilization = null,
        public int|float|string $preserveRecent = 0,
        public int|string|null $blockThreshold = null,
        public int|float|string|null $contextUtilization = null,
    ) {
        $this->assertFinite('utilization', $utilization);
        $this->assertFinite('contextUtilization', $contextUtilization);
        $this->assertFinite('preserveRecent', $this->preserveRecent);

        if (is_int($blockThreshold) && $blockThreshold <= 0) {
            throw new \InvalidArgumentException('blockThreshold must be a positive token count or a percentage below 100%.');
        }
        $this->threshold = match (true) {
            is_int($blockThreshold) => $blockThreshold,
            $blockThreshold === null && $threshold !== null => max(0, $threshold),
            default => null,
        };
        $this->thresholdShare = is_string($blockThreshold)
            ? self::parseShare($blockThreshold, 'blockThreshold', allowZero: false, allowFull: false)
            : null;

        if (
            (is_int($contextUtilization) && $contextUtilization < 1000)
            || (is_float($contextUtilization) && ($contextUtilization <= 0 || $contextUtilization > 1))
        ) {
            throw new \InvalidArgumentException('contextUtilization must be a fraction up to 1.0, a percentage up to 100%, or a token count of at least 1,000.');
        }
        $this->utilizationTokens = is_int($contextUtilization) ? $contextUtilization : null;
        $this->utilization = match (true) {
            is_string($contextUtilization) => self::parseShare($contextUtilization, 'contextUtilization', allowZero: false, allowFull: true),
            is_float($contextUtilization) => $contextUtilization,
            $contextUtilization === null && $utilization !== null => max(0.0, $utilization),
            default => null,
        };
        $this->preservedMatches = is_string($this->preserveRecent)
            ? self::parseShare($this->preserveRecent, 'preserveRecent', allowZero: true, allowFull: false)
            : max(0.0, (float) $this->preserveRecent);
    }

    public function thresholdTokens(Model $model): ?int
    {
        return $this->thresholdShare === null
            ? $this->threshold
            : (int) ceil(round($this->thresholdShare * self::window($model), 9));
    }

    public function hasThreshold(): bool
    {
        return $this->threshold !== null || $this->thresholdShare !== null;
    }

    public function preserveRecentValue(): float
    {
        return $this->preservedMatches;
    }

    public function defersArrival(): bool
    {
        return $this->utilization !== null || $this->utilizationTokens !== null || $this->preservedMatches > 0;
    }

    public function reached(ContextState $context): bool
    {
        $share = $this->utilizationTokens === null
            ? $this->utilization
            : $this->utilizationTokens / self::window($context->agent->model());

        return $share === null || $context->overflow || $context->utilization >= $share;
    }

    public function checkFits(Model $model): void
    {
        if ($this->utilizationTokens === null) {
            return;
        }
        $limit = $model->contextWindowLimit();
        if (!$limit) {
            error_log('The model has no context window limit against which to validate contextUtilization.');
        } elseif ($this->utilizationTokens > $limit) {
            throw new \InvalidArgumentException(sprintf(
                'contextUtilization (%d tokens) exceeds the model context window (%d tokens).',
                $this->utilizationTokens,
                $limit,
            ));
        }
    }

    private static function parseShare(string $value, string $field, bool $allowZero, bool $allowFull): float
    {
        if (preg_match('/\A[0-9]+(?:\.[0-9]+)?%\z/', $value) === 1) {
            $percent = (float) substr($value, 0, -1);
            if (($percent > 0 || $allowZero) && ($percent < 100 || ($allowFull && $percent === 100.0))) {
                return $percent / 100;
            }
        }

        throw new \InvalidArgumentException(sprintf('%s has an invalid percentage "%s".', $field, $value));
    }

    private static function window(Model $model): int
    {
        return $model->contextWindowLimit() ?: ModelMetadata::DEFAULT_CONTEXT_WINDOW_LIMIT;
    }

    private function assertFinite(string $field, float|int|string|null $value): void
    {
        if (is_float($value) && !is_finite($value)) {
            throw new \InvalidArgumentException(sprintf('%s must be a finite number.', $field));
        }
    }
}
