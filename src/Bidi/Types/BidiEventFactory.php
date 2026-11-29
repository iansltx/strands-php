<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

final class BidiEventFactory
{
    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): BidiOutputEvent
    {
        return match ($data['type'] ?? null) {
            BidiConnectionStartEvent::TYPE => BidiConnectionStartEvent::fromArray($data),
            BidiConnectionWarningEvent::TYPE => BidiConnectionWarningEvent::fromArray($data),
            BidiResponseStartEvent::TYPE => BidiResponseStartEvent::fromArray($data),
            BidiResponseStopEvent::TYPE => BidiResponseStopEvent::fromArray($data),
            BidiConnectionStopEvent::TYPE => BidiConnectionStopEvent::fromArray($data),
            BidiBargeInEvent::TYPE => BidiBargeInEvent::fromArray($data),
            BidiAudioDeltaEvent::TYPE => BidiAudioDeltaEvent::fromArray($data),
            BidiAudioStartEvent::TYPE => BidiAudioStartEvent::fromArray($data),
            BidiAudioStopEvent::TYPE => BidiAudioStopEvent::fromArray($data),
            BidiTextStartEvent::TYPE => BidiTextStartEvent::fromArray($data),
            BidiTextStopEvent::TYPE => BidiTextStopEvent::fromArray($data),
            BidiTextDeltaEvent::TYPE => BidiTextDeltaEvent::fromArray($data),
            BidiTextBlockEvent::TYPE => BidiTextBlockEvent::fromArray($data),
            BidiReasoningStartEvent::TYPE => BidiReasoningStartEvent::fromArray($data),
            BidiReasoningStopEvent::TYPE => BidiReasoningStopEvent::fromArray($data),
            BidiReasoningDeltaEvent::TYPE => BidiReasoningDeltaEvent::fromArray($data),
            BidiReasoningBlockEvent::TYPE => BidiReasoningBlockEvent::fromArray($data),
            BidiTranscriptStartEvent::TYPE => BidiTranscriptStartEvent::fromArray($data),
            BidiTranscriptStopEvent::TYPE => BidiTranscriptStopEvent::fromArray($data),
            BidiTranscriptDeltaEvent::TYPE => BidiTranscriptDeltaEvent::fromArray($data),
            BidiTranscriptBlockEvent::TYPE => BidiTranscriptBlockEvent::fromArray($data),
            BidiConnectionRestartEvent::TYPE => BidiConnectionRestartEvent::fromArray($data),
            BidiUsageEvent::TYPE => BidiUsageEvent::fromArray($data),
            BidiToolUseBlocksEvent::TYPE => BidiToolUseBlocksEvent::fromArray($data),
            BidiToolResultMessageEvent::TYPE => BidiToolResultMessageEvent::fromArray($data),
            default => throw new \InvalidArgumentException('Unknown Bidi output event type.'),
        };
    }
}
