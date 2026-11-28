<?php

declare(strict_types=1);

namespace Strands\Messages;

/** Opaque reasoning data scoped to the provider that can use it. */
final readonly class ReasoningProviderData implements \JsonSerializable
{
    /** @param array<string, mixed> $data */
    public function __construct(public string $provider, public string $modelId, public array $data = [])
    {
    }

    /** @return array{provider: string, modelId: string, data: array<string, mixed>|\stdClass} */
    public function jsonSerialize(): array
    {
        return [
            'provider' => $this->provider,
            'modelId' => $this->modelId,
            'data' => $this->data === [] ? new \stdClass() : $this->data,
        ];
    }

    public static function fromArray(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }
        if (!is_array($value) || !is_string($value['provider'] ?? null) || !is_string($value['modelId'] ?? null)) {
            return null;
        }

        $data = $value['data'] ?? null;
        if ($data instanceof \stdClass) {
            $data = get_object_vars($data);
        }
        if (!is_array($data)) {
            return null;
        }
        $fields = [];
        foreach ($data as $name => $field) {
            if (is_string($name)) {
                $fields[$name] = $field;
            }
        }

        return new self($value['provider'], $value['modelId'], $fields);
    }
}
