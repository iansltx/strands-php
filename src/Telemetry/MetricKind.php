<?php

declare(strict_types=1);

namespace Strands\Telemetry;

enum MetricKind: string
{
    case Counter = 'counter';
    case Histogram = 'histogram';
}
