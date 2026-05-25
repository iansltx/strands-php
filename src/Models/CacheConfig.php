<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class CacheConfig implements \JsonSerializable
{
    public function __construct(
        public string $strategy = "auto",
        public string $type = "default",
        public ?string $ttl = null,
        public ?string $toolsTtl = null,
        public ?string $messagesTtl = null,
    ) {
        if (!in_array($this->strategy, ["auto", "anthropic"], true)) {
            throw new \InvalidArgumentException(
                "Cache strategy must be auto or anthropic.",
            );
        }
    }

    /**
     * @return array{
     *     strategy: string,
     *     type: string,
     *     ttl?: string,
     *     toolsTtl?: string,
     *     messagesTtl?: string
     * }
     */
    public function toArray(): array
    {
        $config = [
            "strategy" => $this->strategy,
            "type" => $this->type,
        ];

        if ($this->ttl !== null) {
            $config["ttl"] = $this->ttl;
        }
        if ($this->toolsTtl !== null) {
            $config["toolsTtl"] = $this->toolsTtl;
        }
        if ($this->messagesTtl !== null) {
            $config["messagesTtl"] = $this->messagesTtl;
        }

        return $config;
    }

    /**
     * @return array{
     *     strategy: string,
     *     type: string,
     *     ttl?: string,
     *     toolsTtl?: string,
     *     messagesTtl?: string
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function ttlForTools(): ?string
    {
        return $this->toolsTtl ?? $this->ttl;
    }

    public function ttlForMessages(): ?string
    {
        return $this->messagesTtl ?? $this->ttl;
    }

    /** @return array{cachePoint: array<string, string>} */
    public function toBedrockCachePoint(?string $ttl = null): array
    {
        $cachePoint = ["type" => $this->type];
        $resolvedTtl = $ttl ?? $this->ttl;
        if ($resolvedTtl !== null) {
            $cachePoint["ttl"] = $resolvedTtl;
        }

        return ["cachePoint" => $cachePoint];
    }

    /** @return array{type: string} */
    public function toAnthropicCacheControl(): array
    {
        return [
            "type" => $this->type === "default" ? "ephemeral" : $this->type,
        ];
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

        return new self(
            strategy: (string) ($config["strategy"] ?? "auto"),
            type: (string) ($config["type"] ?? "default"),
            ttl: self::optionalString($config, "ttl"),
            toolsTtl: self::optionalString(
                $config,
                "toolsTtl",
                "toolsTTL",
                "tools_ttl",
                "toolTtl",
                "toolTTL",
                "tool_ttl",
                "ttlTool",
            ),
            messagesTtl: self::optionalString(
                $config,
                "messagesTtl",
                "messagesTTL",
                "messages_ttl",
                "messageTtl",
                "messageTTL",
                "message_ttl",
                "ttlMessages",
            ),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function optionalString(
        array $config,
        string ...$keys,
    ): ?string {
        foreach ($keys as $key) {
            if (array_key_exists($key, $config) && $config[$key] !== null) {
                return (string) $config[$key];
            }
        }

        return null;
    }
}
