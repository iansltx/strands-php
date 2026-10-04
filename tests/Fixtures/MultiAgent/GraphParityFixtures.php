<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures\MultiAgent;

use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Models\Metrics;
use Strands\Models\Model;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelContentBlockStartEvent;
use Strands\Models\ModelContentBlockStopEvent;
use Strands\Models\ModelMessageStartEvent;
use Strands\Models\ModelMessageStopEvent;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Models\Usage;

/**
 * Deterministic scripted models used by the upstream graph parity tests.
 *
 * Nothing here touches the network or sleeps; every turn is fully scripted so the
 * graph assertions stay reproducible.
 */
final class GraphParityFixtures
{
    /**
     * Model that emits a reasoning block followed by a text block.
     *
     * Mirrors the upstream `ReasoningBlock` + `TextBlock` turn that drives the
     * dependency reasoning-filtering check.
     */
    public static function reasoningThenTextModel(
        string $reasoningText,
        string $text,
        Usage $usage = new Usage(1, 1),
    ): Model {
        return new class ($reasoningText, $text, $usage) extends Model {
            public function __construct(
                private readonly string $reasoningText,
                private readonly string $text,
                private readonly Usage $usage,
            ) {
                parent::__construct(["modelId" => "reasoning-scripted"]);
            }

            /**
             * @param list<Message> $messages
             * @return iterable<ModelStreamEvent>
             */
            public function stream(
                array $messages,
                ?StreamOptions $options = null,
            ): iterable {
                yield new ModelMessageStartEvent(Role::Assistant);
                yield new ModelContentBlockStartEvent([
                    "type" => "reasoningContentStart",
                ]);
                yield new ModelContentBlockDeltaEvent([
                    "type" => "reasoningContentDelta",
                    "reasoningContent" => ["text" => $this->reasoningText],
                ]);
                yield new ModelContentBlockStopEvent();
                yield new ModelContentBlockStartEvent();
                yield new ModelContentBlockDeltaEvent([
                    "type" => "textDelta",
                    "text" => $this->text,
                ]);
                yield new ModelContentBlockStopEvent();
                yield new ModelMessageStopEvent(StopReason::EndTurn);
                yield new ModelMetadataEvent(
                    $this->usage,
                    new Metrics(10.0),
                );
            }
        };
    }

    /**
     * Model reporting a fixed usage payload, including optional cache counters.
     */
    public static function usageModel(string $text, Usage $usage): Model
    {
        return new class ($text, $usage) extends Model {
            public function __construct(
                private readonly string $text,
                private readonly Usage $usage,
            ) {
                parent::__construct(["modelId" => "usage-scripted"]);
            }

            /**
             * @param list<Message> $messages
             * @return iterable<ModelStreamEvent>
             */
            public function stream(
                array $messages,
                ?StreamOptions $options = null,
            ): iterable {
                yield from GraphParityFixtures::textTurn(
                    $this->text,
                    $this->usage,
                    20.0,
                );
            }
        };
    }

    /**
     * Model that always reports an error stop reason.
     */
    public static function failingModel(string $text): Model
    {
        return new class ($text) extends Model {
            public function __construct(private readonly string $text)
            {
                parent::__construct(["modelId" => "failing-scripted"]);
            }

            /**
             * @param list<Message> $messages
             * @return iterable<ModelStreamEvent>
             */
            public function stream(
                array $messages,
                ?StreamOptions $options = null,
            ): iterable {
                yield new ModelMessageStartEvent(Role::Assistant);
                yield new ModelContentBlockStartEvent();
                yield new ModelContentBlockDeltaEvent([
                    "type" => "textDelta",
                    "text" => $this->text,
                ]);
                yield new ModelContentBlockStopEvent();
                yield new ModelMessageStopEvent(StopReason::Error);
            }
        };
    }

    /**
     * Plain text turn with a scripted usage payload.
     *
     * @return list<ModelStreamEvent>
     */
    public static function textTurn(
        string $text,
        ?Usage $usage = null,
        float $latencyMs = 12.5,
    ): array {
        return [
            new ModelMessageStartEvent(Role::Assistant),
            new ModelContentBlockStartEvent(),
            new ModelContentBlockDeltaEvent([
                "type" => "textDelta",
                "text" => $text,
            ]),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent(StopReason::EndTurn),
            new ModelMetadataEvent(
                $usage ?? new Usage(2, 3),
                new Metrics($latencyMs),
            ),
        ];
    }
}
