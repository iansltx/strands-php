<?php

declare(strict_types=1);

namespace Strands\Telemetry;

interface TelemetryPropagator
{
    /**
     * @param array<string, string> $carrier
     * @return array<string, string>
     */
    public function inject(
        TelemetryContext $context,
        array $carrier = [],
    ): array;

    /** @param array<string, string> $carrier */
    public function extract(array $carrier): ?TelemetryContext;
}
