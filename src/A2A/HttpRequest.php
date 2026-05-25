<?php

declare(strict_types=1);

namespace Strands\A2A;

use Psr\Http\Message\ServerRequestInterface;

final readonly class HttpRequest
{
    /** @param array<string, string|list<string>> $headers */
    public function __construct(
        public string $method,
        public string $path,
        public string $body = "",
        public array $headers = [],
    ) {
        if ($method === "") {
            throw new \InvalidArgumentException(
                "A2A HTTP request method must be a non-empty string.",
            );
        }

        if ($path === "") {
            throw new \InvalidArgumentException(
                "A2A HTTP request path must be a non-empty string.",
            );
        }
    }

    public static function fromPsr(ServerRequestInterface $request): self
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[$name] = array_values($values);
        }

        return new self(
            method: $request->getMethod(),
            path: $request->getUri()->getPath(),
            body: (string) $request->getBody(),
            headers: $headers,
        );
    }

    public function header(string $name): ?string
    {
        $normalized = strtolower($name);
        foreach ($this->headers as $headerName => $value) {
            if (strtolower($headerName) !== $normalized) {
                continue;
            }

            if (is_array($value)) {
                return implode(", ", $value);
            }

            return $value;
        }

        return null;
    }
}
