<?php

declare(strict_types=1);

namespace Strands\A2A;

use GuzzleHttp\ClientInterface;

final readonly class A2ARemoteConfig
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $endpoint,
        public ?ClientInterface $client = null,
        public array $headers = [],
        public string $protocolVersion = "1.0",
        public string $agentCardPath = "/.well-known/agent-card.json",
        public ?string $agentCardUrl = null,
        public ?string $executorId = null,
        public ?string $name = null,
        public ?string $description = null,
    ) {
        if ($endpoint === "") {
            throw new \InvalidArgumentException(
                "A2A remote endpoint must be a non-empty string.",
            );
        }

        if ($protocolVersion === "") {
            throw new \InvalidArgumentException(
                "A2A protocol version must be a non-empty string.",
            );
        }

        if ($agentCardPath === "") {
            throw new \InvalidArgumentException(
                "A2A agent card path must be a non-empty string.",
            );
        }

        foreach ($headers as $name => $value) {
            if ($name === "" || $value === "") {
                throw new \InvalidArgumentException(
                    "A2A remote headers must use non-empty string names and values.",
                );
            }
        }
    }

    public function discoveredCardUrl(): string
    {
        if ($this->agentCardUrl !== null) {
            return $this->agentCardUrl;
        }

        if (str_ends_with(strtolower($this->endpoint), ".json")) {
            return $this->endpoint;
        }

        $path = str_starts_with($this->agentCardPath, "/")
            ? $this->agentCardPath
            : "/" . $this->agentCardPath;

        return rtrim($this->endpoint, "/") . $path;
    }

    public function defaultExecutorId(): string
    {
        if ($this->executorId !== null && $this->executorId !== "") {
            return $this->executorId;
        }

        $host = (string) (parse_url($this->endpoint, PHP_URL_HOST) ?? "a2a");
        $path = trim(
            (string) (parse_url($this->endpoint, PHP_URL_PATH) ?? ""),
            "/",
        );
        $source = $host . ($path !== "" ? "-" . $path : "");
        $normalized = strtolower(
            trim((string) preg_replace("/[^a-z0-9_-]+/i", "-", $source), "-"),
        );

        return $normalized !== "" ? $normalized : "a2a-agent";
    }
}
