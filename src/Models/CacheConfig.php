<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class CacheConfig implements \JsonSerializable
{
    public function __construct(
        public string $strategy = "auto",
        public string $type = "default",
        public ?string $ttl = null,
        public bool|string|null $toolsTtl = null,
        public bool|string|null $messagesTtl = null,
        public string|false|null $cacheKey = null,
        public bool|string $systemPromptTtl = true,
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
     *     toolsTtl?: bool|string,
     *     cacheKey?: string|false,
     *     systemPromptTtl?: bool|string,
     *     messagesTtl?: bool|string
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

        if ($this->cacheKey !== null) {
            $config["cacheKey"] = $this->cacheKey;
        }
        if ($this->systemPromptTtl !== true) {
            $config["systemPromptTtl"] = $this->systemPromptTtl;
        }

        return $config;
    }

    /**
     * @return array{
     *     strategy: string,
     *     type: string,
     *     ttl?: string,
     *     toolsTtl?: bool|string,
     *     cacheKey?: string|false,
     *     systemPromptTtl?: bool|string,
     *     messagesTtl?: bool|string
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function ttlForTools(): ?string
    {
        return is_string($this->toolsTtl) ? $this->toolsTtl : ($this->toolsTtl === false ? null : $this->ttl);
    }

    public function ttlForSystem(): ?string
    {
        return is_string($this->systemPromptTtl) ? $this->systemPromptTtl : $this->ttl;
    }

    public function resolvedCacheKey(?string $sessionId = null): ?string
    {
        if ($this->cacheKey === false) {
            return null;
        }

        return $this->cacheKey ?? ($sessionId === null ? null : "strands-" . $sessionId);
    }

    public function ttlForMessages(): ?string
    {
        return is_string($this->messagesTtl) ? $this->messagesTtl : ($this->messagesTtl === false ? null : $this->ttl);
    }

    /** @return array{cachePoint: array<string, string>} */
    public function toBedrockCachePoint(?string $ttl = null): array
    {
        $cachePoint = ["type" => $this->type];
        $resolvedTtl = $ttl ?? $this->ttl;
        if ($resolvedTtl !== null && $resolvedTtl !== "") {
            $cachePoint["ttl"] = $resolvedTtl;
        }

        return ["cachePoint" => $cachePoint];
    }

    /** @return array{type: string, ttl?: string} */
    public function toAnthropicCacheControl(?string $ttl = null): array
    {
        $control = ["type" => $this->type === "default" ? "ephemeral" : $this->type];
        $resolvedTtl = $ttl ?? $this->ttl;
        if ($resolvedTtl !== null && $resolvedTtl !== "") {
            $control["ttl"] = $resolvedTtl;
        }

        return $control;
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
            toolsTtl: self::optionalSection(
                $config,
                "toolsTtl",
                "toolsTTL",
                "tools_ttl",
                "toolTtl",
                "toolTTL",
                "tool_ttl",
                "ttlTool",
            ),
            cacheKey: self::cacheKeyFrom($config),
            systemPromptTtl: self::optionalSection($config, "systemPromptTtl", "system_prompt_ttl") ?? true,
            messagesTtl: self::optionalSection(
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

    /** @param array<string, mixed> $config */
    private static function cacheKeyFrom(array $config): string|false|null
    {
        $key = $config["cacheKey"] ?? ($config["cache_key"] ?? null);
        if ($key === false || $key === null || is_string($key)) {
            return $key;
        }

        throw new \InvalidArgumentException("Cache key must be a string, false, or null.");
    }

    /** @param array<string, mixed> $config */
    private static function optionalSection(array $config, string ...$keys): bool|string|null
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $config)) {
                $value = $config[$key];
                if ($value === null || is_bool($value) || is_string($value)) {
                    return $value;
                }
                throw new \InvalidArgumentException("Cache section TTL must be a string, boolean, or null.");
            }
        }

        return null;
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
