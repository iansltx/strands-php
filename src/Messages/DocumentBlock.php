<?php

declare(strict_types=1);

namespace Strands\Messages;

use Strands\Support\Json;

final readonly class DocumentBlock implements ContentBlock
{
    /**
     * @param array{bytes?: string, text?: string, content?: list<array{text: string}>, location?: S3Location|array<string, mixed>} $source
     * @param array{enabled: bool}|null $citations
     */
    public function __construct(
        public string $name,
        public string $format,
        public array $source,
        public ?array $citations = null,
        public ?string $context = null,
    ) {
        $keys = array_intersect(array_keys($source), [
            "bytes",
            "text",
            "content",
            "location",
        ]);
        if (count($keys) !== 1) {
            throw new \InvalidArgumentException(
                "Document source must include exactly one source variant.",
            );
        }
    }

    public function type(): string
    {
        return "documentBlock";
    }

    /** @return array{document: array<string, mixed>} */
    public function toArray(): array
    {
        $source = $this->source;
        if (($source["location"] ?? null) instanceof S3Location) {
            $source["location"] = $source["location"]->toArray();
        }

        return [
            "document" => Json::omitNull([
                "name" => $this->name,
                "format" => $this->format,
                "source" => $source,
                "citations" => $this->citations,
                "context" => $this->context,
            ]),
        ];
    }

    /** @return array{document: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{document: array<string, mixed>} $data */
    public static function fromArray(array $data): self
    {
        $document = $data["document"];
        $source = $document["source"];
        if (!is_array($source)) {
            throw new \InvalidArgumentException(
                "Document source must be an array.",
            );
        }

        $citations =
            isset($document["citations"]) && is_array($document["citations"])
                ? $document["citations"]
                : null;
        /** @var array{enabled: bool}|null $citations */

        return new self(
            name: (string) $document["name"],
            format: (string) $document["format"],
            source: $source,
            citations: $citations,
            context: isset($document["context"])
                ? (string) $document["context"]
                : null,
        );
    }
}
