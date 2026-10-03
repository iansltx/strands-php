<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\ModelMetadataEvent;
use Strands\Support\Json;
use Strands\Models\StreamOptions;
use Strands\Plugins\ModelDecorator;

final class TelemetryModel extends ModelDecorator
{
    public function __construct(
        Model $inner,
        private readonly Telemetry $telemetry,
    ) {
        parent::__construct($inner);
    }

    public function telemetry(): Telemetry
    {
        return $this->telemetry;
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(
        array $messages,
        ?StreamOptions $options = null,
    ): iterable {
        if (!$this->telemetry->config->enabled) {
            yield from $this->inner->stream($messages, $options);

            return;
        }

        $attributes = $this->streamAttributes();
        $attributes['gen_ai.input.messages'] = $this->telemetry->config->redact(
            'gen_ai.input.messages',
            Json::encode($messages),
        );
        if ($options?->systemPrompt !== null) {
            $attributes['gen_ai.system_instructions'] = $this->telemetry->config->redact(
                'gen_ai.system_instructions',
                Json::encode($options->systemPrompt),
            );
        }
        $span = $this->telemetry->tracer->startSpan(
            'model.stream',
            $attributes,
        );
        $eventCount = 0;

        try {
            foreach ($this->inner->stream($messages, $options) as $event) {
                $eventCount++;
                if ($event instanceof ModelMetadataEvent && $event->usage !== null) {
                    TelemetryUsage::record($span, $event->usage);
                }
                yield $event;
            }

            $span->setAttribute('stream.event_count', $eventCount);
            $this->telemetry->meter->increment(
                'model.stream.calls',
                1,
                array_replace($attributes, ['status' => 'ok']),
            );
            $this->telemetry->meter->record(
                'model.stream.events',
                $eventCount,
                $attributes,
            );
        } catch (\Throwable $exception) {
            $span->recordException($exception);
            $this->telemetry->meter->increment(
                'model.stream.calls',
                1,
                array_replace($attributes, ['status' => 'error']),
            );

            throw $exception;
        } finally {
            $span->end();
        }
    }

    /** @return array<string, bool|int|float|string|null> */
    private function streamAttributes(): array
    {
        $attributes = $this->telemetry->config->attributes;
        $attributes['service.name'] = $this->telemetry->config->serviceName;

        $modelId = $this->modelId();
        if ($modelId !== null) {
            $attributes['model.id'] = $modelId;
        }

        return $attributes;
    }
}
