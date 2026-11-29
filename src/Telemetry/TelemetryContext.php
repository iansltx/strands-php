<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class TelemetryContext implements \JsonSerializable
{
    /** @param array<string, string> $baggage */
    public function __construct(
        public string $traceId,
        public string $spanId,
        public string $traceFlags = "01",
        public array $baggage = [],
        public ?string $parentSpanId = null,
    ) {
        self::assertHex($this->traceId, 32, "traceId");
        self::assertHex($this->spanId, 16, "spanId");
        self::assertHex($this->traceFlags, 2, "traceFlags");
        if ($this->parentSpanId !== null) {
            self::assertHex($this->parentSpanId, 16, 'parentSpanId');
        }

        foreach ($this->baggage as $key => $value) {
            if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $key) !== 1) {
                throw new \InvalidArgumentException(
                    "Baggage keys must be valid W3C tokens.",
                );
            }
        }
    }

    /** @param array<string, string> $baggage */
    public static function create(
        ?string $traceId = null,
        ?string $spanId = null,
        string $traceFlags = "01",
        array $baggage = [],
        ?string $parentSpanId = null,
    ): self {
        return new self(
            traceId: $traceId ?? bin2hex(random_bytes(16)),
            spanId: $spanId ?? bin2hex(random_bytes(8)),
            traceFlags: $traceFlags,
            baggage: $baggage,
            parentSpanId: $parentSpanId,
        );
    }

    /** @internal */
    public static function childOf(?self $parent): self
    {
        if ($parent === null) {
            return self::create();
        }

        return self::create(
            traceId: $parent->traceId,
            traceFlags: $parent->traceFlags,
            baggage: $parent->baggage,
            parentSpanId: $parent->spanId,
        );
    }

    public static function fromTraceParent(
        string $traceParent,
        string $baggage = "",
    ): ?self {
        if (
            preg_match(
                '/^00-([a-f0-9]{32})-([a-f0-9]{16})-([a-f0-9]{2})$/',
                $traceParent,
                $matches,
            ) !== 1 ||
            $matches[1] === str_repeat('0', 32) ||
            $matches[2] === str_repeat('0', 16)
        ) {
            return null;
        }

        return new self(
            traceId: $matches[1],
            spanId: $matches[2],
            traceFlags: $matches[3],
            baggage: self::parseBaggage($baggage),
        );
    }

    /** Baggage propagates independently of trace context; start a local trace when needed. */
    public static function fromBaggage(string $header): ?self
    {
        $baggage = self::parseBaggage($header);

        return $baggage === [] ? null : self::create(baggage: $baggage);
    }

    public function traceParent(): string
    {
        return sprintf(
            "00-%s-%s-%s",
            $this->traceId,
            $this->spanId,
            $this->traceFlags,
        );
    }

    public function baggageHeader(): ?string
    {
        if ($this->baggage === []) {
            return null;
        }

        $pairs = [];
        foreach ($this->baggage as $key => $value) {
            $pairs[] = $key . "=" . rawurlencode($value);
        }

        return implode(",", $pairs);
    }

    /** @return array{trace_id: string, span_id: string, trace_flags: string, baggage: array<string, string>} */
    public function toArray(): array
    {
        return [
            "trace_id" => $this->traceId,
            "span_id" => $this->spanId,
            "trace_flags" => $this->traceFlags,
            "baggage" => $this->baggage,
        ];
    }

    /** @return array{trace_id: string, span_id: string, trace_flags: string, baggage: array<string, string>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private static function assertHex(
        string $value,
        int $length,
        string $field,
    ): void {
        if (preg_match('/^[a-f0-9]{' . $length . '}$/', $value) !== 1) {
            throw new \InvalidArgumentException(
                sprintf(
                    "%s must be a %d-character lowercase hex string.",
                    $field,
                    $length,
                ),
            );
        }
    }

    /** @return array<string, string> */
    private static function parseBaggage(string $header): array
    {
        if ($header === "") {
            return [];
        }

        $baggage = [];
        foreach (explode(",", $header) as $pair) {
            $parts = explode("=", trim($pair), 2);
            if (count($parts) !== 2) {
                continue;
            }

            $key = trim($parts[0]);
            $value = trim(explode(';', $parts[1], 2)[0]);
            if (
                preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $key) !== 1 ||
                preg_match('/[^\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]/', $value) === 1 ||
                preg_match('/%(?![0-9A-Fa-f]{2})/', $value) === 1
            ) {
                continue;
            }
            // Metadata is not part of the value; '+' is literal, not form encoding.
            $baggage[$key] ??= rawurldecode($value);
        }

        return $baggage;
    }
}
