<?php

declare(strict_types=1);

namespace Strands\Storage\Embeddings;

use Strands\Memory\AwsHttpClient;
use Strands\Storage\StorageError;
use Strands\Support\Json;

/** Bedrock Titan Text Embeddings over InvokeModel. */
final readonly class BedrockEmbedder implements Embedder
{
    private AwsHttpClient $client;
    private string $endpoint;

    public function __construct(
        private string $modelId = 'amazon.titan-embed-text-v2:0',
        ?string $region = null,
        ?AwsHttpClient $client = null,
        ?string $endpoint = null,
    ) {
        if ($client !== null && $region !== null) {
            throw new \InvalidArgumentException('Configure the Bedrock region on the supplied AWS client.');
        }
        if (trim($modelId) === '') {
            throw new \InvalidArgumentException('The Bedrock embedder requires a model identifier.');
        }
        $this->client = $client ?? new AwsHttpClient(region: $region);
        $region = $this->client->region();
        $suffix = str_starts_with($region, 'cn-') ? 'amazonaws.com.cn' : 'amazonaws.com';
        $this->endpoint = $endpoint ?? sprintf('https://bedrock-runtime.%s.%s', $region, $suffix);
    }

    public function embed(string $text): array
    {
        try {
            $response = $this->client->request(
                'bedrock',
                $this->endpoint,
                'POST',
                '/model/' . rawurlencode($this->modelId) . '/invoke',
                Json::encode(['inputText' => $text]),
                'application/json',
                ['accept' => 'application/json'],
            );
            if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
                throw new StorageError('Bedrock embedding request returned HTTP ' . $response->getStatusCode() . '.');
            }
            $result = Json::decodeObject((string) $response->getBody());
        } catch (StorageError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new StorageError('Bedrock embedding request failed.', previous: $error);
        }
        $embedding = $result['embedding'] ?? null;
        if (!is_array($embedding) || !array_is_list($embedding) || $embedding === []) {
            throw new StorageError('The Bedrock response did not include a Titan embedding vector.');
        }
        $values = [];
        foreach ($embedding as $value) {
            if ((!is_float($value) && !is_int($value)) || !is_finite($value)) {
                throw new StorageError('The Bedrock embedding contains a non-numeric or non-finite component.');
            }
            $values[] = (float) $value;
        }

        return $values;
    }
}
