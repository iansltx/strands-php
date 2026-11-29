<?php

declare(strict_types=1);

namespace Strands\Models;

/** @internal */
final class VercelPromptCache
{
    /**
     * @param array<string, mixed> $options
     * @param list<array{role: string, content: string|list<array<string, mixed>>, providerOptions?: array<string, mixed>}> $prompt
     * @param list<array<string, mixed>> $tools
     */
    public static function apply(
        array &$options,
        array &$prompt,
        array &$tools,
        CacheConfig $config,
        string $provider,
        string $modelId,
        ?string $capability,
        int $trailing,
    ): void {
        if ($config->strategy === 'auto' && $capability === 'unsupported') {
            return;
        }
        if ($provider === 'openai') {
            self::openAI($options, $config);
            return;
        }
        $bedrock = $provider === 'amazon-bedrock';
        if ($bedrock) {
            $caching = $capability === 'cachePoints' || ($capability === null && preg_match('/claude|anthropic/i', $modelId) === 1);
            if ($config->strategy === 'auto' && !$caching) {
                return;
            }
        } elseif ($provider !== 'anthropic') {
            return;
        }

        $nova = $bedrock && BedrockCacheSupport::novaSupportsPoints($modelId);
        if (!$bedrock && $config->toolsTtl !== false && $tools !== []) {
            $last = array_key_last($tools);
            $tools[$last]['providerOptions'] = self::markerOptions($tools[$last], false, $config->ttlForTools());
        }
        if ($config->systemPromptTtl !== false && ($prompt[0]['role'] ?? null) === 'system') {
            $prompt[0]['providerOptions'] = self::markerOptions($prompt[0], $bedrock, $nova ? null : $config->ttlForSystem());
        }
        if ($config->messagesTtl === false) {
            return;
        }

        for ($index = count($prompt) - 1; $index >= 0; $index--) {
            $message = $prompt[$index];
            if (!in_array($message['role'], ['user', 'tool'], true) || !is_array($message['content'])) {
                continue;
            }
            for ($partIndex = count($message['content']) - 1; $partIndex >= 0; $partIndex--) {
                if ($trailing > 0) {
                    $trailing--;
                    continue;
                }
                $part = $message['content'][$partIndex];
                if (self::acceptsPoint($part, $bedrock, $nova)) {
                    $message['content'][$partIndex]['providerOptions'] = self::markerOptions($part, $bedrock, $nova ? null : $config->ttlForMessages());
                    $prompt[$index] = $message;
                    return;
                }
            }
        }
    }

    /** @param array<string, mixed> $part */
    private static function acceptsPoint(array $part, bool $bedrock, bool $nova): bool
    {
        if ($nova) {
            return $part['type'] === 'text';
        }
        if ($bedrock && $part['type'] === 'file') {
            $mime = $part['mediaType'] ?? null;

            return is_string($mime) && ($mime === 'application/pdf' || str_starts_with($mime, 'image/'));
        }

        return true;
    }

    /** @param array<string, mixed> $options */
    private static function openAI(array &$options, CacheConfig $config): void
    {
        $providers = (array) ($options['providerOptions'] ?? []);
        $openai = (array) ($providers['openai'] ?? []);
        $key = $config->resolvedCacheKey();
        if ($key !== null && !array_key_exists('promptCacheKey', $openai)) {
            $openai['promptCacheKey'] = $key;
        }
        if (in_array($config->ttl, ['in_memory', '24h'], true) && !array_key_exists('promptCacheRetention', $openai)) {
            $openai['promptCacheRetention'] = $config->ttl;
        }
        if ($openai !== []) {
            $providers['openai'] = $openai;
            $options['providerOptions'] = $providers;
        }
    }

    /**
     * @param array<string, mixed> $target
     * @return array<string, mixed>
     */
    private static function markerOptions(array $target, bool $bedrock, ?string $ttl): array
    {
        $provider = $bedrock ? 'bedrock' : 'anthropic';
        $key = $bedrock ? 'cachePoint' : 'cacheControl';
        $marker = ['type' => $bedrock ? 'default' : 'ephemeral'];
        if ($ttl !== null && $ttl !== '') {
            $marker['ttl'] = $ttl;
        }
        /** @var array<string, mixed> $providers */
        $providers = (array) ($target['providerOptions'] ?? []);
        $providers[$provider] = array_replace((array) ($providers[$provider] ?? []), [$key => $marker]);

        return $providers;
    }
}
