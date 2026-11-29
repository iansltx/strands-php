<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

use Strands\Messages\Message;

final readonly class BidiContentMetadata implements \JsonSerializable
{
    public function __construct(public string $kind, public string $status)
    {
        Wire::literal($kind, ['text', 'reasoning', 'transcript']);
        Wire::literal($status, ['pending', 'complete', 'incomplete']);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'status' => $this->status];
    }

    /** @return array<string, string> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(Wire::string($data, 'kind'), Wire::string($data, 'status'));
    }

    public function applyTo(Message $message): Message
    {
        $metadata = $message->metadata ?? [];
        $custom = isset($metadata['custom']) ? Wire::map($metadata, 'custom') : [];
        $custom['bidi'] = $this->toArray();
        $metadata['custom'] = $custom;
        return $message->withMetadata($metadata);
    }
}
