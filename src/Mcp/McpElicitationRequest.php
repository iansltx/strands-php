<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpElicitationRequest implements \JsonSerializable
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public string $elicitationId = '',
        public string $message = '',
        public string $url = '',
        public array $raw = [],
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $elicitationId = $data['elicitationId'] ?? $data['id'] ?? '';
        if (!is_string($elicitationId)) {
            $elicitationId = '';
        }

        $message = $data['message'] ?? '';
        if (!is_string($message)) {
            $message = '';
        }

        $url = $data['url'] ?? '';
        if (!is_string($url)) {
            $url = '';
        }

        return new self($elicitationId, $message, $url, $data);
    }

    /** @return 'form'|'url' */
    public function mode(): string
    {
        return match ($this->raw['mode'] ?? null) {
            'form' => 'form',
            'url' => 'url',
            default => $this->url === '' ? 'form' : 'url',
        };
    }

    /** @return array<string, mixed>|null */
    public function requestedSchema(): ?array
    {
        $schema = $this->raw['requestedSchema'] ?? null;

        return is_array($schema) ? $schema : null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = $this->raw;
        if ($this->elicitationId !== '') {
            $data['elicitationId'] = $this->elicitationId;
        }
        if ($this->message !== '') {
            $data['message'] = $this->message;
        }
        if ($this->url !== '') {
            $data['url'] = $this->url;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
