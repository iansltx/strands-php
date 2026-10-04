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
            && $this->cacheWriteInputTokens === null;
    }

    /**
     * Sum two slices of usage from consecutive model calls.
     *
     * Provider totals add up only when both slices reported one. A slice that never saw
     * a provider total must not inherit one, otherwise `TelemetryUsage` would read the
     * sum back as proof that cache tokens sit inside `inputTokens` and drop them from
     * context sizing.
     */
    public function plus(self $other): self
    {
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
            providerTotalTokens: $this->providerTotalTokens === null
                || $other->providerTotalTokens === null
                ? null
                : $this->providerTotalTokens + $other->providerTotalTokens,
        );
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        // `totalTokens` stays a derived convenience value here and the reported counter is
        // deliberately not serialized: `toArray()` is the persisted shape consumed by
        // `fromArray()`, and writing the provider total under a second key would either
        // change the snapshot format or re-enter as a fabricated provider total.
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
     * Any `totalTokens`/`total_tokens`/`totalTokenCount` key in `$data` is ignored on
     * purpose. In this shape the key is this class' own derived total, not a provider
     * counter, and reading it back would make `input + output == total` true for every
     * usage — which silently flips the cache-convention inference in
     * {@see \Strands\Telemetry\TelemetryUsage::totalPromptTokens()} onto the subset
     * branch and undercounts context size for disjoint providers. Provider payloads go
     * through {@see self::fromProviderPayload()} instead.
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
        );
    }

    /**
     * Deserialize a raw provider `usage` payload, keeping its reported total.
     *
     * Adds {@see self::fromArray()}'s parsing with the provider's own total key
     * (`totalTokens`, `total_tokens`, `totalTokenCount`). Providers that publish no total
     * (Anthropic, Ollama) keep `null` and fall back to the derived sum; the Anthropic
     * adapter computes the upstream four-counter total itself because Anthropic bills
     * `input_tokens` separately from its cache counters.
     *
     * @param array<string, mixed> $data
     */
    public static function fromProviderPayload(array $data): self
    {
        $usage = self::fromArray($data);

        return new self(
            inputTokens: $usage->inputTokens,
            outputTokens: $usage->outputTokens,
            cacheReadInputTokens: $usage->cacheReadInputTokens,
            cacheWriteInputTokens: $usage->cacheWriteInputTokens,
            providerTotalTokens: self::providerTotalFrom($data),
        );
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
