<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class TelemetryConfig
{
    /** @var list<string>|null */
    public ?array $unredactedAttributes;

    /** @var bool|\Closure(string): bool|list<callable(string): bool> */
    public bool|\Closure|array $baggageProcessor;

    public bool $usageOnModelSpansOnly;
    public bool $useLatestInvocationTokens;
    public bool $latestGenAiConventions;

    public bool $spanAttributesOnly;
    public bool $includeToolDefinitions;

    /**
     * @param bool|callable(string): bool|list<callable(string): bool> $baggageProcessor
     * @param array<string, bool|int|float|string|null> $attributes
     * @param list<string>|null $unredactedAttributes Null preserves content unless the environment opts into redaction.
     */
    public function __construct(
        public bool $enabled = true,
        public string $serviceName = "strands-php",
        public array $attributes = [],
        ?array $unredactedAttributes = null,
        bool|callable|array $baggageProcessor = false,
    ) {
        $this->baggageProcessor = is_callable($baggageProcessor)
            ? \Closure::fromCallable($baggageProcessor) : $baggageProcessor;
        $flags = self::conventionFlags();
        $this->usageOnModelSpansOnly = in_array('gen_ai_usage_on_model_spans_only', $flags, true);
        $this->useLatestInvocationTokens = in_array('gen_ai_use_latest_invocation_tokens', $flags, true);
        $this->latestGenAiConventions = in_array('gen_ai_latest_experimental', $flags, true);
        $endpoint = getenv('OTEL_EXPORTER_OTLP_ENDPOINT');
        $this->spanAttributesOnly = in_array('gen_ai_span_attributes_only', $flags, true) ||
            (is_string($endpoint) && str_contains(strtolower($endpoint), 'langfuse'));
        $this->includeToolDefinitions = in_array('gen_ai_tool_definitions', $flags, true);
        if ($unredactedAttributes === null) {
            foreach ($flags as $token) {
                if (str_starts_with($token, 'gen_ai_unredacted_attributes=')) {
                    $value = substr($token, strlen('gen_ai_unredacted_attributes='));
                    $unredactedAttributes = array_values(array_filter(
                        array_map(
                            static fn(string $pattern): string => trim($pattern),
                            explode(';', $value)
                        ),
                        static fn(string $pattern): bool => $pattern !== ''
                    ));
                    break;
                }
            }
        }
        $this->unredactedAttributes = $unredactedAttributes;

        if ($this->serviceName === "") {
            throw new \InvalidArgumentException("serviceName cannot be empty.");
        }
    }

    /**
     * @internal
     * @return list<string>
     */
    public static function conventionFlags(): array
    {
        $optIn = getenv('OTEL_SEMCONV_STABILITY_OPT_IN');

        return array_map(trim(...), explode(',', $optIn === false ? '' : $optIn));
    }

    public function redact(string $attribute, string $value): string
    {
        if ($this->unredactedAttributes === null) {
            return $value;
        }
        foreach ($this->unredactedAttributes as $pattern) {
            if (
                $pattern === $attribute ||
                (str_ends_with($pattern, '*') && substr_count($pattern, '*') === 1 &&
                    str_starts_with($attribute, substr($pattern, 0, -1)))
            ) {
                return $value;
            }
        }

        return '[REDACTED]';
    }

    public function stampBaggageKey(string $key): bool
    {
        if (is_bool($this->baggageProcessor)) {
            return $this->baggageProcessor;
        }
        $predicates = $this->baggageProcessor instanceof \Closure
            ? [$this->baggageProcessor] : $this->baggageProcessor;
        foreach ($predicates as $predicate) {
            if ($predicate($key)) {
                return true;
            }
        }

        return false;
    }

    public function resource(): TelemetryResource
    {
        return TelemetryResource::fromConfig($this);
    }
}
