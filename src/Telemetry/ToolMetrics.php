<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final class ToolMetrics implements \JsonSerializable
{
    /** @param array<string, mixed> $tool */
    public function __construct(
        public array $tool,
        public int $callCount = 0,
        public int $successCount = 0,
        public int $errorCount = 0,
        public float $totalTime = 0.0,
    ) {
    }

    /**
     * @param array<string, mixed> $tool
     * @param array<string, bool|int|float|string|null> $attributes
     */
    public function addCall(
        array $tool,
        float $duration,
        bool $success,
        MetricsClient $metricsClient,
        array $attributes = [],
    ): void {
        $this->tool = $tool;
        $this->callCount++;
        $this->totalTime += $duration;

        $metricsClient->toolCallCount->add(1, $attributes);
        $metricsClient->toolDuration->record($duration, $attributes);
        if ($success) {
            $this->successCount++;
            $metricsClient->toolSuccessCount->add(1, $attributes);
        } else {
            $this->errorCount++;
            $metricsClient->toolErrorCount->add(1, $attributes);
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'tool_info' => [
                'tool_use_id' => (string) ($this->tool['toolUseId'] ?? 'N/A'),
                'name' => (string) ($this->tool['name'] ?? 'unknown'),
                'input_params' => $this->tool['input'] ?? [],
            ],
            'execution_stats' => [
                'call_count' => $this->callCount,
                'success_count' => $this->successCount,
                'error_count' => $this->errorCount,
                'total_time' => $this->totalTime,
                'average_time' => $this->callCount > 0
                    ? $this->totalTime / $this->callCount
                    : 0.0,
                'success_rate' => $this->callCount > 0
                    ? $this->successCount / $this->callCount
                    : 0.0,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
