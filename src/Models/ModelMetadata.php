<?php

declare(strict_types=1);

namespace Strands\Models;

/** Published provider context-window limits from the upstream SDKs. */
final class ModelMetadata
{
    public const int DEFAULT_CONTEXT_WINDOW_LIMIT = 200_000;

    /** @var array<string, int> */
    private const array CONTEXT_WINDOW_LIMITS = [
        'claude-sonnet-4-6' => 1_000_000,
        'claude-sonnet-4-20250514' => 1_000_000,
        'claude-sonnet-4-5' => 200_000,
        'claude-sonnet-4-5-20250929' => 200_000,
        'claude-opus-4-6' => 1_000_000,
        'claude-opus-4-6-20260205' => 1_000_000,
        'claude-opus-4-7' => 1_000_000,
        'claude-opus-4-7-20260416' => 1_000_000,
        'claude-opus-4-8' => 1_000_000,
        'claude-opus-5' => 1_000_000,
        'claude-opus-5-5' => 1_000_000,
        'claude-fable-5' => 1_000_000,
        'claude-fable-5-1' => 1_000_000,
        'claude-sonnet-5' => 1_000_000,
        'claude-sonnet-5-5' => 1_000_000,
        'claude-haiku-5-5' => 1_000_000,
        'claude-opus-4-5' => 200_000,
        'claude-opus-4-5-20251101' => 200_000,
        'claude-opus-4-20250514' => 200_000,
        'claude-opus-4-1' => 200_000,
        'claude-opus-4-1-20250805' => 200_000,
        'claude-haiku-4-5' => 200_000,
        'claude-haiku-4-5-20251001' => 200_000,
        'claude-3-7-sonnet-20250219' => 200_000,
        'claude-3-5-sonnet-20241022' => 200_000,
        'claude-3-5-sonnet-20240620' => 200_000,
        'claude-3-5-haiku-20241022' => 200_000,
        'claude-3-opus-20240229' => 200_000,
        'claude-3-haiku-20240307' => 200_000,
        'anthropic.claude-sonnet-4-6' => 1_000_000,
        'anthropic.claude-sonnet-4-20250514-v1:0' => 1_000_000,
        'anthropic.claude-sonnet-4-5-20250929-v1:0' => 200_000,
        'anthropic.claude-opus-4-6-v1' => 1_000_000,
        'anthropic.claude-opus-4-7' => 1_000_000,
        'anthropic.claude-opus-4-8' => 1_000_000,
        'anthropic.claude-opus-5' => 1_000_000,
        'anthropic.claude-opus-5-5' => 1_000_000,
        'anthropic.claude-fable-5' => 1_000_000,
        'anthropic.claude-fable-5-1' => 1_000_000,
        'anthropic.claude-sonnet-5' => 1_000_000,
        'anthropic.claude-sonnet-5-5' => 1_000_000,
        'anthropic.claude-haiku-5-5' => 1_000_000,
        'anthropic.claude-opus-4-5-20251101-v1:0' => 200_000,
        'anthropic.claude-opus-4-20250514-v1:0' => 200_000,
        'anthropic.claude-opus-4-1-20250805-v1:0' => 200_000,
        'anthropic.claude-haiku-4-5-20251001-v1:0' => 200_000,
        'anthropic.claude-haiku-4-5@20251001' => 200_000,
        'anthropic.claude-3-7-sonnet-20250219-v1:0' => 200_000,
        'anthropic.claude-3-7-sonnet-20240620-v1:0' => 200_000,
        'anthropic.claude-3-5-sonnet-20241022-v2:0' => 200_000,
        'anthropic.claude-3-5-sonnet-20240620-v1:0' => 200_000,
        'anthropic.claude-3-5-haiku-20241022-v1:0' => 200_000,
        'anthropic.claude-3-opus-20240229-v1:0' => 200_000,
        'anthropic.claude-3-haiku-20240307-v1:0' => 200_000,
        'anthropic.claude-3-sonnet-20240229-v1:0' => 200_000,
        'anthropic.claude-mythos-preview' => 1_000_000,
        'amazon.nova-pro-v1:0' => 300_000,
        'amazon.nova-lite-v1:0' => 300_000,
        'amazon.nova-micro-v1:0' => 128_000,
        'amazon.nova-premier-v1:0' => 1_000_000,
        'amazon.nova-2-lite-v1:0' => 1_000_000,
        'amazon.nova-2-pro-preview-20251202-v1:0' => 1_000_000,
        'zai.glm-4.7' => 203_000,
        'gpt-6-astra' => 1_050_000,
        'gpt-6.1-sol' => 1_050_000,
        'gpt-6-sol' => 1_050_000,
        'gpt-6-luna' => 1_050_000,
        'gpt-5.6' => 1_050_000,
        'gpt-5.6-sol' => 1_050_000,
        'gpt-5.6-terra' => 1_050_000,
        'gpt-5.6-luna' => 1_050_000,
        'gpt-5.5' => 1_050_000,
        'gpt-5.5-pro' => 1_050_000,
        'gpt-5.4' => 1_050_000,
        'gpt-5.4-pro' => 1_050_000,
        'gpt-5.4-mini' => 272_000,
        'gpt-5.4-nano' => 272_000,
        'gpt-5.2' => 272_000,
        'gpt-5.2-pro' => 272_000,
        'gpt-5.1' => 272_000,
        'gpt-5' => 272_000,
        'gpt-5-mini' => 272_000,
        'gpt-5-nano' => 272_000,
        'gpt-5-pro' => 128_000,
        'gpt-4.1' => 1_047_576,
        'gpt-4.1-mini' => 1_047_576,
        'gpt-4.1-nano' => 1_047_576,
        'gpt-4o' => 128_000,
        'gpt-4o-mini' => 128_000,
        'gpt-4-turbo' => 128_000,
        'o3' => 200_000,
        'o3-mini' => 200_000,
        'o3-pro' => 200_000,
        'o4-mini' => 200_000,
        'o1' => 200_000,
        'gemini-2.5-flash' => 1_048_576,
        'gemini-2.5-flash-lite' => 1_048_576,
        'gemini-2.5-pro' => 1_048_576,
        'gemini-2.0-flash' => 1_048_576,
        'gemini-2.0-flash-lite' => 1_048_576,
        'gemini-3-pro-preview' => 1_048_576,
        'gemini-3-flash-preview' => 1_048_576,
        'gemini-3.6-flash' => 1_048_576,
        'gemini-3.5-flash' => 1_048_576,
        'gemini-3.5-flash-lite' => 1_048_576,
        'gemini-3.1-flash-lite' => 1_048_576,
        'gemini-3.1-pro-preview' => 1_048_576,
        'gemini-3.1-flash-lite-preview' => 1_048_576,
        'mistral-large-latest' => 262_144,
        'mistral-large-2512' => 262_144,
        'mistral-large-3' => 262_144,
        'mistral-medium-latest' => 131_072,
        'mistral-medium-2505' => 131_072,
        'mistral-small-latest' => 131_072,
        'mistral-small-3-2-2506' => 131_072,
    ];

    public static function contextWindowLimit(string $modelId): ?int
    {
        $candidate = $modelId;
        while (true) {
            if (isset(self::CONTEXT_WINDOW_LIMITS[$candidate])) {
                return self::CONTEXT_WINDOW_LIMITS[$candidate];
            }
            $dot = strpos($candidate, '.');
            if ($dot === false) {
                return null;
            }
            $candidate = substr($candidate, $dot + 1);
        }
    }
}
