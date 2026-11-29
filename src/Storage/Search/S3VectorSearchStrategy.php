<?php

declare(strict_types=1);

namespace Strands\Storage\Search;

use Strands\Memory\AwsHttpClient;
use Strands\Storage\Embeddings\BedrockEmbedder;
use Strands\Storage\Embeddings\Embedder;
use Strands\Storage\S3Storage;
use Strands\Storage\Storage;
use Strands\Storage\StorageError;
use Strands\Storage\StorageKey;
use Strands\Storage\StorageSearchResult;
use Strands\Support\Json;

/** Derived S3 Vectors index for an S3 bucket and its storage namespaces. */
final readonly class S3VectorSearchStrategy implements RemovableSearchStrategy
{
    /** @var array{vectorBucketName: string, indexName: string} */
    private array $target;

    public function __construct(
        string $vectorBucketName,
        string $indexName,
        private ?Embedder $embedder = null,
        private int $maxResults = 10,
        private ?AwsHttpClient $client = null,
        private ?string $endpoint = null,
        private ?int $dimensions = null,
    ) {
        if (trim($vectorBucketName) === '' || trim($indexName) === '') {
            throw new \InvalidArgumentException('An S3 vector bucket and index are required.');
        }
        if ($maxResults < 1 || $maxResults > 10_000 || ($dimensions !== null && ($dimensions < 1 || $dimensions > 4096))) {
            throw new \InvalidArgumentException('S3 Vectors requires 1 to 10,000 results and 1 to 4,096 dimensions.');
        }
        $this->target = ['vectorBucketName' => $vectorBucketName, 'indexName' => $indexName];
    }

    public function index(Storage $storage, string $key, string $data): void
    {
        $storage = self::requireS3($storage);
        if ($data === '' || preg_match('//u', $data) !== 1 || $data === "\xEF\xBB\xBF") {
            $this->remove($storage, $key);
            return;
        }
        $text = str_starts_with($data, "\xEF\xBB\xBF") ? substr($data, 3) : $data;
        $vector = $this->embedding($storage, $text);
        $this->request($storage, 'PutVectors', ['vectors' => [[
            'key' => $storage->prefix() . StorageKey::normalize($key), 'data' => ['float32' => $vector],
        ]]]);
    }

    public function remove(Storage $storage, string $key): void
    {
        $storage = self::requireS3($storage);
        $this->request($storage, 'DeleteVectors', ['keys' => [$storage->prefix() . StorageKey::normalize($key)]]);
    }

    public function search(Storage $storage, string $query): array
    {
        $storage = self::requireS3($storage);
        $prefix = $storage->prefix();
        $request = ['queryVector' => ['float32' => $this->embedding($storage, $query)], 'topK' => $this->maxResults, 'returnDistance' => true];
        $results = [];
        $seen = [];
        $scanned = 0;
        do {
            $response = $this->request($storage, 'QueryVectors', $request);
            $vectors = $response['vectors'] ?? [];
            if (!is_array($vectors) || !array_is_list($vectors)) {
                throw new StorageError('S3 Vectors returned an invalid result list.');
            }
            foreach (array_slice($vectors, 0, $this->maxResults - $scanned) as $vector) {
                $scanned++;
                $key = is_array($vector) ? ($vector['key'] ?? null) : null;
                if (!is_string($key) || strlen($key) <= strlen($prefix) || !str_starts_with($key, $prefix)) {
                    continue;
                }
                $distance = $vector['distance'] ?? null;
                $score = (is_float($distance) || is_int($distance)) && is_finite($distance) && $distance >= 0 ? 1.0 / (1.0 + $distance) : 0.0;
                $results[] = new StorageSearchResult(substr($key, strlen($prefix)), $score);
            }
            $token = $response['nextToken'] ?? null;
            if ($token !== null) {
                if (!is_string($token) || $token === '' || isset($seen[$token]) || count($seen) >= $this->maxResults) {
                    throw new StorageError('S3 Vectors returned an invalid pagination token.');
                }
                $seen[$token] = true;
                $request['nextToken'] = $token;
            }
        } while ($token !== null && $scanned < $this->maxResults);

        return $results;
    }

    /** @return non-empty-list<float> */
    private function embedding(S3Storage $storage, string $text): array
    {
        $embedder = $this->embedder ?? new BedrockEmbedder(client: $storage->awsClient());
        $embedding = $embedder->embed($text);
        $length = count($embedding);
        if ($embedding === [] || $length > 4096 || ($this->dimensions !== null && $length !== $this->dimensions)) {
            throw new StorageError('The embedding dimension does not match the S3 vector index.');
        }
        foreach ($embedding as $value) {
            if (!is_finite($value) || abs($value) > 3.4028234663852886e38) {
                throw new StorageError('An S3 vector component lies outside the float32 range.');
            }
        }

        return $embedding;
    }

    /**
     * @param 'PutVectors'|'DeleteVectors'|'QueryVectors' $operation
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function request(S3Storage $storage, string $operation, array $fields): array
    {
        $client = $this->client ?? $storage->awsClient();
        $region = $client->region();
        $suffix = str_starts_with($region, 'cn-') ? 'amazonaws.com.cn' : 'amazonaws.com';
        $endpoint = $this->endpoint ?? sprintf('https://s3vectors.%s.%s', $region, $suffix);
        try {
            $response = $client->request('s3vectors', $endpoint, 'POST', '/' . $operation, Json::encode($this->target + $fields), 'application/json');
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                throw new StorageError('S3 Vectors ' . $operation . ' returned HTTP ' . $status . '.');
            }

            return $operation === 'QueryVectors' ? Json::decodeObject((string) $response->getBody()) : [];
        } catch (StorageError $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new StorageError('S3 Vectors ' . $operation . ' failed.', previous: $error);
        }
    }

    private static function requireS3(Storage $storage): S3Storage
    {
        if (!$storage instanceof S3Storage) {
            throw new StorageError('S3 vector search requires S3Storage.');
        }

        return $storage;
    }
}
