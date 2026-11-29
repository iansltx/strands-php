<?php

declare(strict_types=1);

namespace Strands\Agent;

use Generator;
use Strands\Exceptions\ModelException;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\Model;
use Strands\Models\ModelInfo;
use Strands\Models\ModelMessageStopEvent;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Models\StreamResult;

/** @internal Cancellation belongs to the agent loop, not to individual providers. */
final class CancellationAwareModelStream extends Model
{
    private bool $streamCancelled = false;

    private ?ModelMetadataEvent $metadata = null;

    public function __construct(private readonly Model $inner)
    {
        parent::__construct();
    }

    public function modelInfo(): ModelInfo
    {
        return $this->inner->modelInfo();
    }

    /**
     * @param list<Message> $messages
     * @return Generator<int, ModelStreamEvent|ContentBlock, mixed, StreamResult>
     */
    public function streamAggregated(array $messages, ?StreamOptions $options = null): Generator
    {
        $this->resetStream();
        try {
            $result = yield from parent::streamAggregated($messages, $options);
        } catch (ModelException $exception) {
            if (!$this->streamCancelled) {
                throw $exception;
            }
            // Only the aggregator can fail after our stream stopped for cancellation:
            // truncated messages and tool JSON from the discarded turn are not errors.
            return $this->cancelledResult();
        }

        return $this->streamCancelled ? $this->cancelledResult() : $result;
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(array $messages, ?StreamOptions $options = null): iterable
    {
        $sawMessageStop = false;
        try {
            foreach ($this->inner->stream($messages, $options) as $event) {
                if ($options?->cancellationSignal?->isCancelled()) {
                    $this->streamCancelled = true;
                    return;
                }
                $sawMessageStop = $sawMessageStop || $event instanceof ModelMessageStopEvent;
                if ($event instanceof ModelMetadataEvent) {
                    $this->metadata = $event;
                }
                yield $event;
            }
        } catch (\Throwable $error) {
            if (!$options?->cancellationSignal?->isCancelled()) {
                throw $error;
            }
            $this->streamCancelled = true;
            return;
        }

        // A provider may abort in flight without emitting messageStop.
        $this->streamCancelled = !$sawMessageStop && ($options?->cancellationSignal?->isCancelled() ?? false);
    }

    private function resetStream(): void
    {
        $this->streamCancelled = false;
        $this->metadata = null;
    }

    private function cancelledResult(): StreamResult
    {
        $message = Message::assistant('Cancelled by user');
        if ($this->metadata !== null && ($this->metadata->usage !== null || $this->metadata->metrics !== null)) {
            $message = new Message($message->role, $message->content, [
                'usage' => $this->metadata->usage?->toArray(),
                'metrics' => $this->metadata->metrics?->toArray(),
            ]);
        }

        return new StreamResult($message, StopReason::Cancelled, $this->metadata);
    }
}
