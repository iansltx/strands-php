<?php

declare(strict_types=1);

namespace Strands\A2A;

use Strands\Support\Json;

final readonly class HttpResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $statusCode,
        public array $headers = [],
        public string $body = "",
    ) {
        if ($statusCode < 100 || $statusCode > 599) {
            throw new \InvalidArgumentException(
                "A2A HTTP response status code must be valid.",
            );
        }
    }

    /** @param array<string, mixed> $payload */
    public static function json(array $payload, int $statusCode = 200): self
    {
        return new self(
            statusCode: $statusCode,
            headers: ["Content-Type" => "application/json"],
            body: Json::encode($payload),
        );
    }

    /** @param list<array<string, mixed>> $payloads */
    public static function eventStream(array $payloads, int $statusCode = 200): self
    {
        $body = "";
        foreach ($payloads as $payload) {
            $body .= "data: " . Json::encode($payload) . "\n\n";
        }

        return new self(
            statusCode: $statusCode,
            headers: [
                "Content-Type" => "text/event-stream",
                "Cache-Control" => "no-cache",
            ],
            body: $body,
        );
    }
}
