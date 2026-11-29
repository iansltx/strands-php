<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Exceptions\JsonValidationError;
use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Support\Json;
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

    /** @param string|list<ContentBlock>|null $systemPrompt */
    public function schemaInstructions(string|array|null $systemPrompt): string
    {
        if (is_array($systemPrompt)) {
            $text = [];
            foreach ($systemPrompt as $block) {
                if ($block instanceof TextBlock) {
                    $text[] = $block->text;
                }
            }
            $systemPrompt = implode("\n\n", $text);
        }
        $instructions = "Respond with JSON that matches this JSON schema:\n" . Json::encode($this->schema);

        return $systemPrompt === null || $systemPrompt === '' ? $instructions : $systemPrompt . "\n\n" . $instructions;
    }

    /** @internal */
    public function parseMessage(Message $message): StructuredOutputValidationResult
    {
        foreach ($message->content as $block) {
            if ($block instanceof JsonBlock) {
                return $this->validateAndHydrate($block->json);
            }
        }
        $text = trim($message->text());
        if ($text === '') {
            return StructuredOutputValidationResult::invalid('Structured output was not found in the model response.');
        }
        try {
            $value = Json::decodeObject($text);
        } catch (JsonValidationError $error) {
            return StructuredOutputValidationResult::invalid('Structured output must be a JSON object: ' . $error->getMessage());
        }

        return $this->validateAndHydrate($value);
    }

    /** @internal */
    public function validateAndHydrate(mixed $value): StructuredOutputValidationResult
    {
        $error = $this->validate($value);
        if ($error !== null) {
            return StructuredOutputValidationResult::invalid($error);
        }
        try {
            return StructuredOutputValidationResult::valid($this->hydrate($value));
        } catch (\Throwable $error) {
            return StructuredOutputValidationResult::invalid('Structured output could not be hydrated: ' . $error->getMessage());
        }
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
