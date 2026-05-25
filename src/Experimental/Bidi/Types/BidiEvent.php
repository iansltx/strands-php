<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

use Strands\Experimental\Bidi\Models\BidiModelTimeoutException;
use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;

abstract readonly class BidiEvent implements \JsonSerializable
{
    public const TYPE = "bidi_event";

    public function type(): string
    {
        return static::TYPE;
    }

    /** @return array<string, mixed> */
    abstract public function toArray(): array;

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param list<mixed> $allowed */
    public static function assertIn(
        mixed $value,
        array $allowed,
        string $field,
    ): void {
        if (!in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException(
                sprintf(
                    "%s must be one of: %s.",
                    $field,
                    implode(", ", array_map("strval", $allowed)),
                ),
            );
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(
        array $data,
    ): BidiInputEvent|BidiOutputEvent {
        $type = (string) ($data["type"] ?? "");

        return match ($type) {
            BidiTextInputEvent::TYPE => new BidiTextInputEvent(
                text: (string) ($data["text"] ?? ""),
                role: (string) ($data["role"] ?? "user"),
            ),
            BidiAudioInputEvent::TYPE => new BidiAudioInputEvent(
                audio: (string) ($data["audio"] ?? ""),
                format: (string) ($data["format"] ?? "pcm"),
                sampleRate: (int) ($data["sample_rate"] ?? 16000),
                channels: (int) ($data["channels"] ?? 1),
            ),
            BidiImageInputEvent::TYPE => new BidiImageInputEvent(
                image: (string) ($data["image"] ?? ""),
                mimeType: (string) ($data["mime_type"] ??
                    "application/octet-stream"),
            ),
            BidiConnectionStartEvent::TYPE => new BidiConnectionStartEvent(
                connectionId: (string) ($data["connection_id"] ?? ""),
                model: (string) ($data["model"] ?? ""),
            ),
            BidiConnectionRestartEvent::TYPE => new BidiConnectionRestartEvent(
                new BidiModelTimeoutException(
                    (string) ($data["message"] ?? "model timeout"),
                ),
            ),
            BidiResponseStartEvent::TYPE => new BidiResponseStartEvent(
                responseId: (string) ($data["response_id"] ?? ""),
            ),
            BidiAudioStreamEvent::TYPE => new BidiAudioStreamEvent(
                audio: (string) ($data["audio"] ?? ""),
                format: (string) ($data["format"] ?? "pcm"),
                sampleRate: (int) ($data["sample_rate"] ?? 16000),
                channels: (int) ($data["channels"] ?? 1),
            ),
            BidiTranscriptStreamEvent::TYPE => new BidiTranscriptStreamEvent(
                delta: is_array($data["delta"] ?? null) ? $data["delta"] : [],
                text: (string) ($data["text"] ?? ""),
                role: (string) ($data["role"] ?? "assistant"),
                isFinal: (bool) ($data["is_final"] ?? false),
                currentTranscript: isset($data["current_transcript"])
                    ? (string) $data["current_transcript"]
                    : null,
            ),
            BidiInterruptionEvent::TYPE => new BidiInterruptionEvent(
                reason: (string) ($data["reason"] ?? "error"),
                interruptedResponseId: isset($data["interrupted_response_id"])
                    ? (string) $data["interrupted_response_id"]
                    : null,
            ),
            BidiResponseCompleteEvent::TYPE => new BidiResponseCompleteEvent(
                responseId: (string) ($data["response_id"] ?? ""),
                stopReason: (string) ($data["stop_reason"] ?? "complete"),
            ),
            BidiUsageEvent::TYPE => new BidiUsageEvent(
                inputTokens: (int) ($data["inputTokens"] ?? 0),
                outputTokens: (int) ($data["outputTokens"] ?? 0),
                totalTokens: (int) ($data["totalTokens"] ?? 0),
            ),
            BidiToolUseStreamEvent::TYPE => new BidiToolUseStreamEvent(
                currentToolUse: self::toolUseBlockFromData($data),
                delta: is_array($data["delta"] ?? null) ? $data["delta"] : null,
            ),
            BidiToolStreamEvent::TYPE => new BidiToolStreamEvent(
                toolUse: self::toolUseBlockFromToolStreamData($data),
                data: self::toolStreamData($data),
            ),
            BidiToolResultEvent::TYPE => new BidiToolResultEvent(
                self::toolResultBlockFromData($data),
            ),
            BidiToolResultMessageEvent::TYPE => new BidiToolResultMessageEvent(
                self::messageFromData($data),
            ),
            BidiConnectionCloseEvent::TYPE => new BidiConnectionCloseEvent(
                connectionId: (string) ($data["connection_id"] ?? ""),
                reason: (string) ($data["reason"] ?? "complete"),
            ),
            BidiErrorEvent::TYPE => new BidiErrorEvent(
                new \RuntimeException(
                    (string) ($data["message"] ?? "bidi error"),
                ),
                is_array($data["details"] ?? null) ? $data["details"] : null,
            ),
            default => throw new \InvalidArgumentException(
                sprintf('Bidi event type "%s" is not supported.', $type),
            ),
        };
    }

    /** @param array<string, mixed> $data */
    private static function toolUseBlockFromData(array $data): ToolUseBlock
    {
        $toolUse =
            $data["current_tool_use"] ??
            ($data["currentToolUse"] ?? ($data["toolUse"] ?? null));

        if (!is_array($toolUse) && is_array($data["delta"] ?? null)) {
            /** @var array<string, mixed> $delta */
            $delta = $data["delta"];
            $toolUse = $delta["toolUse"] ?? null;
        }

        return self::toolUseBlockFromMixed($toolUse);
    }

    /** @param array<string, mixed> $data */
    private static function toolUseBlockFromToolStreamData(
        array $data,
    ): ToolUseBlock {
        $stream = is_array($data["tool_stream_event"] ?? null)
            ? $data["tool_stream_event"]
            : [];
        /** @var array<string, mixed> $stream */

        return self::toolUseBlockFromMixed(
            $stream["tool_use"] ??
                ($data["tool_use"] ?? ($data["toolUse"] ?? null)),
        );
    }

    private static function toolUseBlockFromMixed(mixed $toolUse): ToolUseBlock
    {
        if (is_array($toolUse) && is_array($toolUse["toolUse"] ?? null)) {
            /** @var array<string, mixed> $inner */
            $inner = $toolUse["toolUse"];

            return ToolUseBlock::fromArray(["toolUse" => $inner]);
        }

        if (is_array($toolUse)) {
            /** @var array<string, mixed> $toolUse */
            return ToolUseBlock::fromArray(["toolUse" => $toolUse]);
        }

        throw new \InvalidArgumentException(
            "Bidi tool use stream event requires tool use data.",
        );
    }

    /** @param array<string, mixed> $data */
    private static function toolResultBlockFromData(
        array $data,
    ): ToolResultBlock {
        $toolResult = $data["tool_result"] ?? ($data["toolResult"] ?? null);
        if (
            is_array($toolResult) &&
            is_array($toolResult["toolResult"] ?? null)
        ) {
            /** @var array<string, mixed> $inner */
            $inner = $toolResult["toolResult"];

            return ToolResultBlock::fromArray(["toolResult" => $inner]);
        }

        if (is_array($toolResult)) {
            /** @var array<string, mixed> $toolResult */
            return ToolResultBlock::fromArray(["toolResult" => $toolResult]);
        }

        throw new \InvalidArgumentException(
            "Bidi tool result event requires tool result data.",
        );
    }

    /** @param array<string, mixed> $data */
    private static function messageFromData(array $data): Message
    {
        if (is_array($data["message"] ?? null)) {
            /** @var array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>} $message */
            $message = $data["message"];

            return Message::fromArray($message);
        }

        throw new \InvalidArgumentException(
            "Bidi tool result message event requires message data.",
        );
    }

    /** @param array<string, mixed> $data */
    private static function toolStreamData(array $data): mixed
    {
        if (is_array($data["tool_stream_event"] ?? null)) {
            /** @var array<string, mixed> $stream */
            $stream = $data["tool_stream_event"];

            return $stream["data"] ?? null;
        }

        return $data["data"] ?? null;
    }
}
