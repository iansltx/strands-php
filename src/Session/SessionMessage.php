<?php

declare(strict_types=1);

namespace Strands\Session;

use Strands\Messages\Message;

final readonly class SessionMessage implements \JsonSerializable
{
    public Message $message;
    public ?Message $redactMessage;
    public string $createdAt;
    public string $updatedAt;

    /**
     * @param Message|array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>} $message
     * @param Message|array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>}|null $redactMessage
     */
    public function __construct(
        Message|array $message,
        public int $messageId,
        Message|array|null $redactMessage = null,
        ?string $createdAt = null,
        ?string $updatedAt = null,
    ) {
        if ($messageId < 0) {
            throw new \InvalidArgumentException(
                "Session message id must not be negative.",
            );
        }

        $this->message = self::coerceMessage($message);
        $this->redactMessage =
            $redactMessage === null
                ? null
                : self::coerceMessage($redactMessage);
        $now = self::utcNowIso();
        $this->createdAt = $createdAt ?? $now;
        $this->updatedAt = $updatedAt ?? $now;
    }

    public static function fromMessage(Message $message, int $index): self
    {
        return new self($message, $index);
    }

    /** @param array<string, mixed> $data */
    public static function fromDict(array $data): self
    {
        $data = SessionCodec::decode($data);
        $message = $data["message"] ?? null;
        if (!is_array($message)) {
            throw new \InvalidArgumentException(
                "Session message payload must contain a message object.",
            );
        }

        $redactMessage =
            $data["redact_message"] ?? ($data["redactMessage"] ?? null);

        return new self(
            message: Message::fromSavedArray(self::messageArray($message)),
            messageId: (int) ($data["message_id"] ?? ($data["messageId"] ?? 0)),
            redactMessage: is_array($redactMessage)
                ? Message::fromSavedArray(self::messageArray($redactMessage))
                : null,
            createdAt: self::stringOrNull(
                $data["created_at"] ?? ($data["createdAt"] ?? null),
            ),
            updatedAt: self::stringOrNull(
                $data["updated_at"] ?? ($data["updatedAt"] ?? null),
            ),
        );
    }

    public function toMessage(): Message
    {
        return $this->redactMessage ?? $this->message;
    }

    /**
     * @param Message|array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>} $message
     */
    public function withRedaction(Message|array $message): self
    {
        return new self(
            message: $this->message,
            messageId: $this->messageId,
            redactMessage: $message,
            createdAt: $this->createdAt,
        );
    }

    public function withCreatedAt(string $createdAt): self
    {
        return new self(
            message: $this->message,
            messageId: $this->messageId,
            redactMessage: $this->redactMessage,
            createdAt: $createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    /** @return array<string, mixed> */
    public function toDict(): array
    {
        return SessionCodec::encode([
            "message" => $this->message->toArray(),
            "message_id" => $this->messageId,
            "redact_message" => $this->redactMessage?->toArray(),
            "created_at" => $this->createdAt,
            "updated_at" => $this->updatedAt,
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->toDict();
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toDict();
    }

    /**
     * @param Message|array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>} $message
     */
    private static function coerceMessage(Message|array $message): Message
    {
        if ($message instanceof Message) {
            return $message;
        }

        return Message::fromArray($message);
    }

    /**
     * @param array<mixed> $message
     * @return array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>}
     */
    private static function messageArray(array $message): array
    {
        $role = $message["role"] ?? null;
        $content = $message["content"] ?? null;
        if (!is_string($role) || !is_array($content)) {
            throw new \InvalidArgumentException(
                "Session message must contain role and content fields.",
            );
        }

        $normalizedContent = [];
        foreach ($content as $block) {
            if (is_array($block)) {
                /** @var array<string, mixed> $block */
                $normalizedContent[] = $block;
            }
        }

        $normalized = [
            "role" => $role,
            "content" => $normalizedContent,
        ];
        if (is_array($message["metadata"] ?? null)) {
            /** @var array<string, mixed> $metadata */
            $metadata = $message["metadata"];
            $normalized["metadata"] = $metadata;
        }

        $trackingId = $message['tracking_id'] ?? $message['trackingId'] ?? $message['id'] ?? null;
        if (is_string($trackingId)) {
            $normalized['tracking_id'] = $trackingId;
        }

        return $normalized;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function utcNowIso(): string
    {
        return new \DateTimeImmutable("now", new \DateTimeZone("UTC"))->format(
            "Y-m-d\TH:i:s.u\Z",
        );
    }
}
