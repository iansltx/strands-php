<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Support\Json;

final readonly class GuardrailConfig implements \JsonSerializable
{
    public function __construct(
        public string $identifier,
        public string $version,
        public string $trace = "enabled",
        public ?string $streamProcessingMode = null,
        public bool $redactInput = true,
        public string $redactInputMessage = "[Input blocked by guardrail]",
        public bool $redactOutput = false,
        public string $redactOutputMessage = "[Output blocked by guardrail]",
        public bool $latestMessageOnly = false,
    ) {
        if ($identifier === '' || $version === '') {
            throw new \InvalidArgumentException('A guardrail requires both a non-empty identifier and version.');
        }
    }

    /** @return array<string, mixed> */
    public function toBedrock(): array
    {
        return Json::omitNull([
            "guardrailIdentifier" => $this->identifier,
            "guardrailVersion" => $this->version,
            "trace" => $this->trace,
            "streamProcessingMode" => $this->streamProcessingMode,
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return Json::omitNull([
            "identifier" => $this->identifier,
            "version" => $this->version,
            "trace" => $this->trace,
            "streamProcessingMode" => $this->streamProcessingMode,
            "redactInput" => $this->redactInput,
            "redactInputMessage" => $this->redactInputMessage,
            "redactOutput" => $this->redactOutput,
            "redactOutputMessage" => $this->redactOutputMessage,
            "latestMessageOnly" => $this->latestMessageOnly,
        ]);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed>|self|null $config */
    public static function from(mixed $config): ?self
    {
        if ($config instanceof self) {
            return $config;
        }

        if (!is_array($config)) {
            return null;
        }

        $identifier = $config["identifier"] ?? $config["guardrailIdentifier"] ?? null;
        $version = $config["version"] ?? $config["guardrailVersion"] ?? null;
        if (!is_string($identifier) || !is_string($version)) {
            return null;
        }

        return new self(
            identifier: $identifier,
            version: $version,
            trace: (string) ($config["trace"] ?? "enabled"),
            streamProcessingMode: isset($config["streamProcessingMode"])
                ? (string) $config["streamProcessingMode"]
                : null,
            redactInput: (bool) ($config["redactInput"] ?? true),
            redactInputMessage: (string) ($config["redactInputMessage"] ?? "[Input blocked by guardrail]"),
            redactOutput: (bool) ($config["redactOutput"] ?? false),
            redactOutputMessage: (string) ($config["redactOutputMessage"] ?? "[Output blocked by guardrail]"),
            latestMessageOnly: (bool) ($config["latestMessageOnly"] ?? false),
        );
    }
}
