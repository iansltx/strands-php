<?php

declare(strict_types=1);

namespace Strands\ContextManager;

/**
 * Conditions that determine when an offload strategy fires.
 *
 * - threshold: token count above which an individual block or message is
 *   offloaded.
 * - utilization: context utilization ratio (0-1+) above which the strategy
 *   fires (message-level strategies only).
 * - preserveRecent: messages to preserve. An integer keeps that many
 *   most-recent matches; a float between 0 and 1 (exclusive) is a ratio of
 *   the matching messages.
 */
final readonly class OffloadConditions
{
    public function __construct(
        public ?int $threshold = null,
        public ?float $utilization = null,
        public int|float $preserveRecent = 0,
    ) {
        $this->assertFinite('threshold', $threshold);
        $this->assertFinite('utilization', $utilization);
        $this->assertFinite('preserveRecent', $preserveRecent);
    }

    private function assertFinite(string $field, int|float|null $value): void
    {
        if ($value !== null && !is_finite($value)) {
            throw new \InvalidArgumentException(sprintf('%s must be a finite number.', $field));
        }
    }
}
