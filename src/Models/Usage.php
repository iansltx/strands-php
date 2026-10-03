<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Support\Json;

final readonly class Usage implements \JsonSerializable
{
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public ?int $cacheReadInputTokens = null,
        public ?int $cacheWriteInputTokens = null,
    ) {
    }

    public function totalTokens(): int
    {
        return $this->inputTokens + $this->outputTokens;
    }

    /** @return array<string, int> */
    public function toArray(): array
    {
        /** @var array<string, int> $data */
        $data = Json::omitNull([
            "inputTokens" => $this->inputTokens,
            "outputTokens" => $this->outputTokens,
            "totalTokens" => $this->totalTokens(),
            "cacheReadInputTokens" => $this->cacheReadInputTokens,
            "cacheWriteInputTokens" => $this->cacheWriteInputTokens,
        ]);

        return $data;
    }

    /** @return array<string, int> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $cacheReadInputTokens = null;
        if (isset($data["cacheReadInputTokens"])) {
            $cacheReadInputTokens = (int) $data["cacheReadInputTokens"];
        } elseif (isset($data["cache_read_input_tokens"])) {
            $cacheReadInputTokens = (int) $data["cache_read_input_tokens"];
        } elseif (isset($data["cacheReadTokens"])) {
            $cacheReadInputTokens = (int) $data["cacheReadTokens"];
        } elseif (isset($data["prompt_tokens_details"]["cached_tokens"])) {
            $cacheReadInputTokens =
                (int) $data["prompt_tokens_details"]["cached_tokens"];
        } elseif (isset($data["input_tokens_details"]["cached_tokens"])) {
            $cacheReadInputTokens = (int) $data["input_tokens_details"]["cached_tokens"];
        } elseif (isset($data["cachedContentTokenCount"])) {
            $cacheReadInputTokens = (int) $data["cachedContentTokenCount"];
        }

        $cacheWriteInputTokens = null;
        if (isset($data["cacheWriteInputTokens"])) {
            $cacheWriteInputTokens = (int) $data["cacheWriteInputTokens"];
        } elseif (isset($data["cache_write_input_tokens"])) {
            $cacheWriteInputTokens = (int) $data["cache_write_input_tokens"];
        } elseif (isset($data["prompt_tokens_details"]["cache_write_tokens"])) {
            $cacheWriteInputTokens = (int) $data["prompt_tokens_details"]["cache_write_tokens"];
        } elseif (isset($data["input_tokens_details"]["cache_write_tokens"])) {
            $cacheWriteInputTokens = (int) $data["input_tokens_details"]["cache_write_tokens"];
        } elseif (isset($data["cacheCreationInputTokens"])) {
            $cacheWriteInputTokens = (int) $data["cacheCreationInputTokens"];
        } elseif (isset($data["cache_creation_input_tokens"])) {
            $cacheWriteInputTokens = (int) $data["cache_creation_input_tokens"];
        }

        return new self(
            inputTokens: (int) ($data["inputTokens"] ??
                ($data["input_tokens"] ?? ($data["prompt_tokens"] ?? 0))),
            outputTokens: (int) ($data["outputTokens"] ??
                ($data["output_tokens"] ?? ($data["completion_tokens"] ?? 0))),
            cacheReadInputTokens: $cacheReadInputTokens,
            cacheWriteInputTokens: $cacheWriteInputTokens,
        );
    }
}
