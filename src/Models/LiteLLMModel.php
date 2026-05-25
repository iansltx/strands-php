<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;

final class LiteLLMModel extends OpenAICompatibleModel
{
    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        string $modelId,
        string $baseUri = 'http://localhost:4000',
        ?string $apiKey = null,
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        parent::__construct($modelId, $baseUri, $apiKey, 'LITELLM_API_KEY', $client, $additionalConfig);
    }
}
