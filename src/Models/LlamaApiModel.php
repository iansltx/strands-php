<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use Strands\Exceptions\ConfigurationException;

/**
 * Llama API chat client.
 *
 * @deprecated The upstream Python SDK deprecated this provider. It remains
 *             available so existing PHP callers keep working.
 */
final class LlamaApiModel extends OpenAICompatibleModel
{
    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = 'llama3.1-70b',
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        $apiKey ??= getenv('LLAMA_API_KEY') !== false ? (string) getenv('LLAMA_API_KEY') : null;
        if ($apiKey === null || $apiKey === '') {
            throw new ConfigurationException('Llama API key must be provided or set in LLAMA_API_KEY.');
        }
        parent::__construct($modelId, 'https://api.llama-api.com', $apiKey, null, $client, $additionalConfig);
    }
}
