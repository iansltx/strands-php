<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Support\Json;

final readonly class Usage implements \JsonSerializable
{
    /**
     * Key spellings providers use for their own total token counter.
     *
     * @var list<string>
     */
    private const array PROVIDER_TOTAL_KEYS = [
        "totalTokens",
        "total_tokens",
        "totalTokenCount",
    ];

    /**
     * @param int|null $providerTotalTokens Total token count exactly as the provider
     *                                      reported it. Upstream `Usage` treats this as a
     *                                      required provider counter rather than a derived
     *                                      one, because it is the only signal that says
     *                                      whether cache counters are already folded into
     *                                      `inputTokens` (OpenAI/Gemini) or disjoint from it
     *                                      (Bedrock/Anthropic). `null` means "the provider
     *                                      never reported one", never "derive it here".
     */
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public ?int $cacheReadInputTokens = null,
        public ?int $cacheWriteInputTokens = null,
        public ?int $providerTotalTokens = null,
    ) {
    }

    /**
     * The provider-reported total when there is one, otherwise the derived sum.
     *
     * Falling back keeps adapters that never report a total (Ollama, scripted models)
     * behaving exactly as before.
     */
    public function totalTokens(): int
    {
        return $this->providerTotalTokens
            ?? $this->inputTokens + $this->outputTokens;
    }

    /**
     * True when no tokens at all have been recorded.
     *
     * Accumulation treats an empty target as an identity seed so the first slice's
     * provider-reported total is carried instead of being summed away.
     */
    public function isEmpty(): bool
    {
        return $this->inputTokens === 0
            && $this->outputTokens === 0
            && $this->cacheReadInputTokens === null
            && $this->cacheWriteInputTokens === null
            && ($this->providerTotalTokens === null || $this->providerTotalTokens === 0);
    }

    /**
     * Sum two slices of usage from consecutive model calls.
     *
     * Totals are independent counters upstream. Preserve every reported total when
     * combining calls, using input + output only for a slice with no reported total.
     */
    public function plus(self $other): self
    {
        if ($this->isEmpty()) {
            return $other;
        }
        if ($other->isEmpty()) {
            return $this;
        }

        return new self(
            inputTokens: $this->inputTokens + $other->inputTokens,
            outputTokens: $this->outputTokens + $other->outputTokens,
            cacheReadInputTokens: self::sumNullable(
                $this->cacheReadInputTokens,
                $other->cacheReadInputTokens,
            ),
            cacheWriteInputTokens: self::sumNullable(
                $this->cacheWriteInputTokens,
                $other->cacheWriteInputTokens,
            ),
            providerTotalTokens: $this->totalTokens() + $other->totalTokens(),
        );
    }

    /**
     * @return array<string, int>
     */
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

    /**
     * @return array<string, int>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Deserialize the canonical `toArray()` shape (sessions, snapshots, graph state).
     *
     * Upstream persists totalTokens alongside the other counters. Retaining that
     * counter is essential for cache-aware context sizing after session or graph
     * restoration. Older payloads without a total still fall back to input + output.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            inputTokens: (int) ($data["inputTokens"] ??
                ($data["input_tokens"] ?? ($data["prompt_tokens"] ?? 0))),
            outputTokens: (int) ($data["outputTokens"] ??
                ($data["output_tokens"] ?? ($data["completion_tokens"] ?? 0))),
            cacheReadInputTokens: self::cacheReadFrom($data),
            cacheWriteInputTokens: self::cacheWriteFrom($data),
            providerTotalTokens: self::providerTotalFrom($data),
        );
    }

    /**
     * Deserialize a raw provider `usage` payload, keeping its reported total.
     *
     * Accepts the provider's own total key (`totalTokens`, `total_tokens`,
     * `totalTokenCount`), as does {@see self::fromArray()}. Providers that publish no total
     * (Anthropic, Ollama) keep `null` and fall back to the derived sum; the Anthropic
     * adapter computes the upstream four-counter total itself because Anthropic bills
     * `input_tokens` separately from its cache counters.
     *
     * @param array<string, mixed> $data
     */
    public static function fromProviderPayload(array $data): self
    {
        return self::fromArray($data);
    }

    /** @param array<string, mixed> $data */
    private static function providerTotalFrom(array $data): ?int
    {
        foreach (self::PROVIDER_TOTAL_KEYS as $key) {
            if (isset($data[$key])) {
                return (int) $data[$key];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private static function cacheReadFrom(array $data): ?int
    {
        if (isset($data["cacheReadInputTokens"])) {
            return (int) $data["cacheReadInputTokens"];
        }
        if (isset($data["cache_read_input_tokens"])) {
            return (int) $data["cache_read_input_tokens"];
        }
        if (isset($data["cacheReadTokens"])) {
            return (int) $data["cacheReadTokens"];
        }
        if (isset($data["prompt_tokens_details"]["cached_tokens"])) {
            return (int) $data["prompt_tokens_details"]["cached_tokens"];
        }
        if (isset($data["input_tokens_details"]["cached_tokens"])) {
            return (int) $data["input_tokens_details"]["cached_tokens"];
        }
        if (isset($data["cachedContentTokenCount"])) {
            return (int) $data["cachedContentTokenCount"];
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private static function cacheWriteFrom(array $data): ?int
    {
        if (isset($data["cacheWriteInputTokens"])) {
            return (int) $data["cacheWriteInputTokens"];
        }
        if (isset($data["cache_write_input_tokens"])) {
            return (int) $data["cache_write_input_tokens"];
        }
        if (isset($data["prompt_tokens_details"]["cache_write_tokens"])) {
            return (int) $data["prompt_tokens_details"]["cache_write_tokens"];
        }
        if (isset($data["input_tokens_details"]["cache_write_tokens"])) {
            return (int) $data["input_tokens_details"]["cache_write_tokens"];
        }
        if (isset($data["cacheCreationInputTokens"])) {
            return (int) $data["cacheCreationInputTokens"];
        }
        if (isset($data["cache_creation_input_tokens"])) {
            return (int) $data["cache_creation_input_tokens"];
        }

        return null;
    }

    private static function sumNullable(?int $target, ?int $source): ?int
    {
        if ($target === null && $source === null) {
            return null;
        }

        return ($target ?? 0) + ($source ?? 0);
    }
}
