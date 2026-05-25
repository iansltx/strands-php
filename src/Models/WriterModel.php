<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\ClientInterface;
use Strands\Exceptions\ConfigurationException;

final class WriterModel extends OpenAICompatibleModel
{
    /** @param array<string, mixed> $additionalConfig */
    public function __construct(
        ?string $apiKey = null,
        string $modelId = 'palmyra-x5',
        ?ClientInterface $client = null,
        array $additionalConfig = [],
    ) {
        $apiKey ??= getenv('WRITER_API_KEY') !== false ? (string) getenv('WRITER_API_KEY') : null;
        if ($apiKey === null || $apiKey === '') {
            throw new ConfigurationException('Writer API key must be provided or set in WRITER_API_KEY.');
        }
        parent::__construct($modelId, 'https://api.writer.com', $apiKey, null, $client, $additionalConfig);
    }
}
