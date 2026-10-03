<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use Strands\Exceptions\ConfigurationException;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Support\Json;

final class MistralModel extends OpenAICompatibleModel
{
    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = 'mistral-small-latest',
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        $apiKey ??= getenv('MISTRAL_API_KEY') !== false ? (string) getenv('MISTRAL_API_KEY') : null;
        if ($apiKey === null || $apiKey === '') {
            throw new ConfigurationException('Mistral API key must be provided or set in MISTRAL_API_KEY.');
        }
        parent::__construct($modelId, 'https://api.mistral.ai', $apiKey, null, $client, $additionalConfig);
    }

    protected function openAIImageUrl(string $url): string
    {
        return $url;
    }

    protected function plainTextSeparator(): string
    {
        return ' ';
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function formatToolResultMessages(ToolResultBlock $block): array
    {
        $parts = [];
        foreach ($block->content as $item) {
            if ($item instanceof JsonBlock) {
                $parts[] = Json::encode($item->json);
            } elseif ($item instanceof TextBlock) {
                $parts[] = $item->text;
            }
        }

        $prefix = strstr($block->toolUseId, '_', true);

        return [[
            'role' => 'tool',
            'name' => is_string($prefix) ? $prefix : $block->toolUseId,
            'tool_call_id' => $block->toolUseId,
            'content' => implode("\n", $parts),
        ]];
    }
}
