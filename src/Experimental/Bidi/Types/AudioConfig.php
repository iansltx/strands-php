<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class AudioConfig implements \JsonSerializable
{
    public function __construct(
        public ?int $inputRate = null,
        public ?int $outputRate = null,
        public ?int $channels = null,
        public ?string $format = null,
        public ?string $voice = null,
    ) {
        if ($this->inputRate !== null) {
            self::assertIn(
                $this->inputRate,
                [16000, 24000, 48000],
                "input_rate",
            );
        }
        if ($this->outputRate !== null) {
            self::assertIn(
                $this->outputRate,
                [16000, 24000, 48000],
                "output_rate",
            );
        }
        if ($this->channels !== null) {
            self::assertIn($this->channels, [1, 2], "channels");
        }
        if ($this->format !== null) {
            self::assertIn(
                $this->format,
                ["pcm", "wav", "opus", "mp3"],
                "format",
            );
        }
    }

    /** @param list<mixed> $allowed */
    private static function assertIn(
        mixed $value,
        array $allowed,
        string $field,
    ): void {
        if (!in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException(
                sprintf(
                    "%s must be one of: %s.",
                    $field,
                    implode(", ", array_map("strval", $allowed)),
                ),
            );
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter(
            [
                "input_rate" => $this->inputRate,
                "output_rate" => $this->outputRate,
                "channels" => $this->channels,
                "format" => $this->format,
                "voice" => $this->voice,
            ],
            static fn(mixed $value): bool => $value !== null,
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
