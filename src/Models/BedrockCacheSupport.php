<?php

declare(strict_types=1);

namespace Strands\Models;

/** @internal Cache point support shared by Bedrock Converse adapters. */
final class BedrockCacheSupport
{
    private const array NOVA_MODELS = ['amazon.nova-pro-v1', 'amazon.nova-lite-v1', 'amazon.nova-micro-v1', 'amazon.nova-2-lite-v1'];

    public static function novaSupportsPoints(string $modelId): bool
    {
        $id = strtolower($modelId);

        return array_any(self::NOVA_MODELS, static fn (string $family): bool => str_contains($id, $family));
    }

    public static function isOpenAIGpt(string $modelId): bool
    {
        $id = strtolower($modelId);

        return str_contains($id, 'openai.') && !str_contains($id, 'gpt-oss');
    }
}
