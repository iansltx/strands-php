<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Models\Usage;

final class TelemetryUsage
{
    public static function record(Span $span, Usage $usage): void
    {
        $span->setAttribute('gen_ai.usage.input_tokens', $usage->inputTokens);
        $span->setAttribute('gen_ai.usage.output_tokens', $usage->outputTokens);
        $optIn = getenv('OTEL_SEMCONV_STABILITY_OPT_IN');
        $latest = in_array(
            'gen_ai_latest_experimental',
            array_map(trim(...), explode(',', $optIn === false ? '' : $optIn)),
            true
        );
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
}
