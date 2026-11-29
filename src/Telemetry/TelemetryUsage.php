<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Models\Usage;

final class TelemetryUsage
{
    public static function record(Span $span, Usage $usage, ?bool $latestConventions = null): void
    {
        $prompt = self::totalPromptTokens($usage, $usage->providerTotalTokens);
        $span->setAttribute('gen_ai.usage.input_tokens', $prompt);
        $span->setAttribute('gen_ai.usage.output_tokens', $usage->outputTokens);
        $span->setAttribute('gen_ai.usage.prompt_tokens', $prompt);
        $span->setAttribute('gen_ai.usage.completion_tokens', $usage->outputTokens);
        $span->setAttribute('gen_ai.usage.total_tokens', $usage->totalTokens());
        $latest = $latestConventions ?? self::usesLatestConventions();
        if ($usage->cacheReadInputTokens !== null) {
            $span->setAttribute('gen_ai.usage.cache_read.input_tokens', $usage->cacheReadInputTokens);
            if (!$latest) {
                $span->setAttribute('gen_ai.usage.cache_read_input_tokens', $usage->cacheReadInputTokens);
            }
        }
        if ($usage->cacheWriteInputTokens !== null) {
            $span->setAttribute('gen_ai.usage.cache_creation.input_tokens', $usage->cacheWriteInputTokens);
            if (!$latest) {
                $span->setAttribute('gen_ai.usage.cache_write_input_tokens', $usage->cacheWriteInputTokens);
            }
        }
    }

    /** @internal */
    public static function usesLatestConventions(): bool
    {
        return in_array('gen_ai_latest_experimental', TelemetryConfig::conventionFlags(), true);
    }

    /**
     * Return the total prompt the model processed, including cached tokens.
     *
     * Providers either fold cache tokens into inputTokens or report them separately; the
     * provider-reported total tells us which. When inputTokens + outputTokens equals the
     * total, the cache is already inside inputTokens (subset convention, e.g. OpenAI/Gemini);
     * otherwise the cache counters are added on top (disjoint convention, e.g. Bedrock and
     * Anthropic, whose input_tokens excludes the cache). When the provider total is unknown
     * the usage is treated as subset and inputTokens is returned as-is, so a total is never
     * inferred from our own derived sum.
     *
     * @see https://github.com/strands-agents/harness-sdk/issues/3546 Upstream a6c2e5e8 regression
     */
    public static function totalPromptTokens(Usage $usage, ?int $providerTotalTokens = null): int
    {
        $providerTotalTokens ??= $usage->providerTotalTokens;
        if (
            $providerTotalTokens !== null &&
            $usage->inputTokens + $usage->outputTokens !== $providerTotalTokens
        ) {
            return $usage->inputTokens + ($usage->cacheReadInputTokens ?? 0)
                + ($usage->cacheWriteInputTokens ?? 0);
        }

        return $usage->inputTokens;
    }
}
