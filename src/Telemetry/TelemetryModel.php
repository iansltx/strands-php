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

        $config = $this->telemetry->config;
        $recordsUsage = !$config->usageOnModelSpansOnly || !$this->telemetry->hasActiveChatSpan($this);
        $attributes = $this->streamAttributes();
        $attributes['gen_ai.input.messages'] = $this->telemetry->config->redact(
            'gen_ai.input.messages',
            $config->latestGenAiConventions ? ContentParts::serializeMessages($messages) : Json::encode($messages),
        );
        $systemInstructions = ContentParts::systemInstructions($options?->systemPrompt);
        if ($systemInstructions !== null) {
            $attributes['gen_ai.system_instructions'] = $this->telemetry->config->redact(
                'gen_ai.system_instructions',
                $systemInstructions,
            );
        }
        $span = $this->telemetry->startSpan(
            'model.stream',
            $attributes,
        );
        $eventCount = 0;
        $completed = false;
        $cancellationStamped = false;

        try {
            foreach ($this->inner->stream($messages, $options) as $event) {
                $eventCount++;
                if ($recordsUsage && $event instanceof ModelMetadataEvent && $event->usage !== null) {
                    TelemetryUsage::record($span, $event->usage, $config->latestGenAiConventions);
                }
                yield $event;
            }

            $completed = true;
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
            $cancellation = self::cancelledType($options);
            if ($cancellation !== null) {
                // Cancellation is neither success nor failure: close the span without an
                // error marker, mirroring upstream end_span_with_cancellation.
                SpanCancellation::endWithCancellation($span, $cancellation);
                $cancellationStamped = true;
            } else {
                $span->recordException($exception);
                $this->telemetry->meter->increment(
                    'model.stream.calls',
                    1,
                    array_replace($attributes, ['status' => 'error']),
                );
            }

            throw $exception;
        } finally {
            if (!$cancellationStamped) {
                $cancellation = $completed ? null : self::cancelledType($options);
                if ($cancellation === null) {
                    $span->end();
                } else {
                    SpanCancellation::endWithCancellation($span, $cancellation);
                }
            }
        }
    }

    /**
     * Cancellation type when the stream option's cancellation signal reports cancelled.
     */
    private static function cancelledType(?StreamOptions $options): ?string
    {
        if ($options === null) {
            return null;
        }

        $signal = $options->cancellationSignal;
        if ($signal === null || !$signal->isCancelled()) {
            return null;
        }

        return SpanCancellation::typeFor($signal);
    }

    /** @return array<string, bool|int|float|string|null> */
    private function streamAttributes(): array
    {
        $attributes = $this->telemetry->config->attributes;
        $attributes['service.name'] = $this->telemetry->config->serviceName;
        $attributes['gen_ai.operation.name'] = 'chat';

        $modelId = $this->modelId();
        if ($modelId !== null) {
            $attributes['model.id'] = $modelId;
        }

        return $attributes;
    }
}
