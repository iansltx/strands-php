<?php

declare(strict_types=1);

namespace Strands\Messages;

final readonly class GuardContentBlock implements ContentBlock
{
    /**
     * @param array{qualifiers?: list<string>, text: string}|null $text
     * @param array{format: string, source: array{bytes: string}}|null $image
     */
    public function __construct(
        public ?array $text = null,
        public ?array $image = null,
    ) {
        if ($text === null && $image === null) {
            throw new \InvalidArgumentException(
                "Guard content must include text or image content.",
            );
        }

        if ($text !== null && $image !== null) {
            throw new \InvalidArgumentException(
                "Guard content cannot include both text and image content.",
            );
        }
    }

    public function type(): string
    {
        return "guardContentBlock";
    }

    /** @return array{guardContent: array<string, mixed>} */
    public function toArray(): array
    {
        $content = [];
        if ($this->text !== null) {
            $content["text"] = $this->text;
        }
        if ($this->image !== null) {
            $content["image"] = $this->image;
        }

        return ["guardContent" => $content];
    }

    /** @return array{guardContent: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{guardContent: array<string, mixed>} $data */
    public static function fromArray(array $data): self
    {
        $guardContent = $data["guardContent"];
        $text =
            isset($guardContent["text"]) && is_array($guardContent["text"])
                ? $guardContent["text"]
                : null;
        $image =
            isset($guardContent["image"]) && is_array($guardContent["image"])
                ? $guardContent["image"]
                : null;

        /** @var array{qualifiers?: list<string>, text: string}|null $text */
        /** @var array{format: string, source: array{bytes: string}}|null $image */
        return new self(text: $text, image: $image);
    }
}
