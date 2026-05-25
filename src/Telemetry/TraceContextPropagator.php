<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class TraceContextPropagator implements TelemetryPropagator
{
    /**
     * @param array<string, string> $carrier
     * @return array<string, string>
     */
    public function inject(
        TelemetryContext $context,
        array $carrier = [],
    ): array {
        $carrier["traceparent"] = $context->traceParent();
        $baggage = $context->baggageHeader();
        if ($baggage !== null) {
            $carrier["baggage"] = $baggage;
        }

        return $carrier;
    }

    /** @param array<string, string> $carrier */
    public function extract(array $carrier): ?TelemetryContext
    {
        $normalized = [];
        foreach ($carrier as $key => $value) {
            $normalized[strtolower($key)] = $value;
        }

        if (!isset($normalized["traceparent"])) {
            return null;
        }

        return TelemetryContext::fromTraceParent(
            $normalized["traceparent"],
            $normalized["baggage"] ?? "",
        );
    }
}
