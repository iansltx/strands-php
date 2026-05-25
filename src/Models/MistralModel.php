<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use Strands\Exceptions\ConfigurationException;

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
}
