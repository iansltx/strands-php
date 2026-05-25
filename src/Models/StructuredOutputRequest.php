<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Tools\SchemaValidator;

final readonly class StructuredOutputRequest implements \JsonSerializable
{
    public const DEFAULT_PROMPT = 'You must format the previous response as structured output.';

    /**
     * @param array<string, mixed> $schema
     * @param class-string|null $outputClass
     */
    public function __construct(
        public string $name,
        public array $schema,
        public ?string $outputClass = null,
        public string $prompt = self::DEFAULT_PROMPT,
        public bool $strict = true,
    ) {
    }

    /** @return array<string, mixed> */
    public function openAIResponseFormat(): array
    {
        return [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => $this->name,
                'schema' => $this->schema,
                'strict' => $this->strict,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function openAIResponsesTextFormat(): array
    {
        return [
            'type' => 'json_schema',
            'name' => $this->name,
            'schema' => $this->schema,
            'strict' => $this->strict,
        ];
    }

    /** @return array<string, mixed> */
    public function geminiGenerationConfig(): array
    {
        return [
            'responseMimeType' => 'application/json',
            'responseSchema' => $this->schema,
        ];
    }

    public function validate(mixed $value): ?string
    {
        return SchemaValidator::validateValue(
            $value,
            $this->schema,
            'structured output',
        );
    }

    public function hydrate(mixed $value): mixed
    {
        if ($this->outputClass === null) {
            return $value;
        }

        if (!is_array($value)) {
            throw new \InvalidArgumentException(
                'Structured output DTO hydration requires a JSON object.',
            );
        }

        /** @var array<string, mixed> $value */
        return StructuredOutputSchema::hydrate($this->outputClass, $value);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'schema' => $this->schema,
            'outputClass' => $this->outputClass,
            'prompt' => $this->prompt,
            'strict' => $this->strict,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
