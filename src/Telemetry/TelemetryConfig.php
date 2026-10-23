<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class TelemetryConfig
{
    /** @var list<string>|null */
    public ?array $unredactedAttributes;

    /** @var bool|\Closure(string): bool|list<callable(string): bool> */
    public bool|\Closure|array $baggageProcessor;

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
        if ($unredactedAttributes === null) {
            $optIn = getenv('OTEL_SEMCONV_STABILITY_OPT_IN');
            foreach (explode(',', $optIn === false ? '' : $optIn) as $token) {
                $token = trim($token);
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
