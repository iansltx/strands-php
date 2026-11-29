<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

use Strands\Messages\Message;

final readonly class BidiToolResultMessageEvent extends BidiEvent
{
    public const string TYPE = 'tool_result_message';

    public function __construct(public Message $message)
    {
    }

    public function type(): string
    {
        return self::TYPE;
    }

    /** @return array{type: string, message: array<string, mixed>} */
    public function toArray(): array
    {
        return ['type' => self::TYPE, 'message' => $this->message->toArray()];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        $message = Wire::map($data, 'message');
        if (!is_string($message['role'] ?? null) || !is_array($message['content'] ?? null) || !array_is_list($message['content'])) {
            throw new \InvalidArgumentException('A Bidi tool result event requires a message.');
        }
        /** @var array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>, tracking_id?: string} $message */
        return new self(Message::fromArray($message));
    }
}
