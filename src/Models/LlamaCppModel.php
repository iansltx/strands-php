<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;

final class LlamaCppModel extends OpenAICompatibleModel
{
    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        string $modelId = 'local-model',
        string $baseUri = 'http://localhost:8080',
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        parent::__construct($modelId, $baseUri, null, null, $client, $additionalConfig);
    }
}
