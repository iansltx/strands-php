<?php

declare(strict_types=1);

namespace Strands\Messages;

use Strands\Support\Json;

final readonly class ReasoningBlock implements ContentBlock
{
    public function __construct(
        public ?string $text = null,
        public ?string $signature = null,
        public ?string $redactedContent = null,
    ) {
    }

    public function type(): string
    {
        return "reasoningBlock";
    }

    /** @return array{reasoningContent: array<string, mixed>} */
    public function toArray(): array
    {
        $reasoningContent = [];
        if ($this->text !== null || $this->signature !== null) {
            $reasoningContent["reasoningText"] = Json::omitNull([
                "text" => $this->text,
                "signature" => $this->signature,
            ]);
        }

        if ($this->redactedContent !== null) {
            $reasoningContent["redactedContent"] = $this->redactedContent;
        }

        return ["reasoningContent" => $reasoningContent];
    }

    /** @return array{reasoning: array<string, string|null>} */
    public function toLegacyArray(): array
    {
        return [
            "reasoning" => Json::omitNull([
                "text" => $this->text,
                "signature" => $this->signature,
                "redactedContent" => $this->redactedContent,
            ]),
        ];
    }

    /** @return array{reasoningContent: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, array<string, mixed>> $data */
    public static function fromArray(array $data): self
    {
        if (
            isset($data["reasoningContent"]) &&
            is_array($data["reasoningContent"])
        ) {
            $reasoning = $data["reasoningContent"];
            $reasoningText =
                isset($reasoning["reasoningText"]) &&
                is_array($reasoning["reasoningText"])
                    ? $reasoning["reasoningText"]
                    : $reasoning;

            return new self(
                text: isset($reasoningText["text"])
                    ? (string) $reasoningText["text"]
                    : null,
                signature: isset($reasoningText["signature"])
                    ? (string) $reasoningText["signature"]
                    : null,
                redactedContent: isset($reasoning["redactedContent"])
                    ? (string) $reasoning["redactedContent"]
                    : null,
            );
        }

        $reasoning = $data["reasoning"];

        return new self(
            text: isset($reasoning["text"])
                ? (string) $reasoning["text"]
                : null,
            signature: isset($reasoning["signature"])
                ? (string) $reasoning["signature"]
                : null,
            redactedContent: isset($reasoning["redactedContent"])
                ? (string) $reasoning["redactedContent"]
                : null,
        );
    }
}
