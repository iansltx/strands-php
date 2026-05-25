<?php

declare(strict_types=1);

namespace Strands\A2A;

final readonly class A2AAgentCard implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $capabilities
     * @param list<string> $defaultInputModes
     * @param list<string> $defaultOutputModes
     * @param list<array<string, mixed>> $skills
     * @param list<array<string, mixed>> $supportedInterfaces
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $name,
        public string $description,
        public string $version,
        public ?string $url = null,
        public array $capabilities = [],
        public array $defaultInputModes = [],
        public array $defaultOutputModes = [],
        public array $skills = [],
        public array $supportedInterfaces = [],
        public array $metadata = [],
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $metadata = $data;
        unset(
            $metadata["name"],
            $metadata["description"],
            $metadata["version"],
            $metadata["url"],
            $metadata["capabilities"],
            $metadata["defaultInputModes"],
            $metadata["defaultOutputModes"],
            $metadata["skills"],
            $metadata["supportedInterfaces"],
        );

        return new self(
            name: (string) ($data["name"] ?? ""),
            description: (string) ($data["description"] ?? ""),
            version: (string) ($data["version"] ?? ""),
            url: isset($data["url"]) && is_string($data["url"])
                ? $data["url"]
                : null,
            capabilities: self::object($data["capabilities"] ?? []),
            defaultInputModes: self::strings($data["defaultInputModes"] ?? []),
            defaultOutputModes: self::strings(
                $data["defaultOutputModes"] ?? [],
            ),
            skills: self::objects($data["skills"] ?? []),
            supportedInterfaces: self::objects(
                $data["supportedInterfaces"] ?? [],
            ),
            metadata: $metadata,
        );
    }

    public function supportsStreaming(): bool
    {
        return (bool) ($this->capabilities["streaming"] ?? false);
    }

    /**
     * @param list<string> $preferredBindings
     * @return array<string, mixed>|null
     */
    public function preferredInterface(
        array $preferredBindings = ["HTTP+JSON", "JSONRPC"],
    ): ?array {
        foreach ($preferredBindings as $binding) {
            foreach ($this->supportedInterfaces as $interface) {
                $protocolBinding = strtoupper(
                    (string) ($interface["protocolBinding"] ?? ""),
                );
                if (
                    $protocolBinding === strtoupper($binding) &&
                    isset($interface["url"]) &&
                    is_string($interface["url"])
                ) {
                    return $interface;
                }
            }
        }

        foreach ($this->supportedInterfaces as $interface) {
            if (isset($interface["url"]) && is_string($interface["url"])) {
                return $interface;
            }
        }

        if ($this->url !== null) {
            return [
                "url" => $this->url,
                "protocolBinding" => "HTTP+JSON",
            ];
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $data = [
            "name" => $this->name,
            "description" => $this->description,
            "version" => $this->version,
            "capabilities" => $this->capabilities,
            "defaultInputModes" => $this->defaultInputModes,
            "defaultOutputModes" => $this->defaultOutputModes,
            "skills" => $this->skills,
            "supportedInterfaces" => $this->supportedInterfaces,
        ];

        if ($this->url !== null) {
            $data["url"] = $this->url;
        }

        foreach ($this->metadata as $key => $value) {
            $data[$key] = $value;
        }

        return $data;
    }

    /** @param mixed $value
     * @return array<string, mixed>
     */
    private static function object(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @param mixed $value
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $strings = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $strings[] = $item;
            }
        }

        return $strings;
    }

    /** @param mixed $value
     * @return list<array<string, mixed>>
     */
    private static function objects(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $objects = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $objects[] = $item;
            }
        }

        return $objects;
    }
}
