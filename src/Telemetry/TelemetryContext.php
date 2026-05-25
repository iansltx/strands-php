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
    ) {
        self::assertHex($this->traceId, 32, "traceId");
        self::assertHex($this->spanId, 16, "spanId");
        self::assertHex($this->traceFlags, 2, "traceFlags");

        foreach ($this->baggage as $key => $value) {
            if ($key === "" || $value === "") {
                throw new \InvalidArgumentException(
                    "Baggage keys and values cannot be empty.",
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
    ): self {
        return new self(
            traceId: $traceId ?? bin2hex(random_bytes(16)),
            spanId: $spanId ?? bin2hex(random_bytes(8)),
            traceFlags: $traceFlags,
            baggage: $baggage,
        );
    }

    public static function fromTraceParent(
        string $traceParent,
        string $baggage = "",
    ): ?self {
        if (
            preg_match(
                '/^00-([a-f0-9]{32})-([a-f0-9]{16})-([a-f0-9]{2})$/',
                strtolower($traceParent),
                $matches,
            ) !== 1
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
            $pairs[] = rawurlencode($key) . "=" . rawurlencode($value);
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

            $key = rawurldecode(trim($parts[0]));
            $value = rawurldecode(trim($parts[1]));
            if ($key !== "" && $value !== "") {
                $baggage[$key] = $value;
            }
        }

        return $baggage;
    }
}
