<?php

declare(strict_types=1);

namespace Strands\VendedMemoryStores;

use Amp\DeferredFuture;
use Amp\Future;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Uri;
use Strands\Memory\MemoryEntry;
use Strands\Memory\MemoryStoreConfig;
use Strands\Memory\MemoryStoreLifecycle;
use Strands\Memory\SearchOptions;
use Strands\Memory\WritableMemoryStore;
use Strands\Runtime\CancellationScope;
use Strands\Support\AwsServiceEndpoint;
use Strands\Support\Identifier;
use Strands\Support\Json;

final class BedrockKnowledgeBaseStore implements WritableMemoryStore, MemoryStoreLifecycle
{
    private readonly MemoryStoreConfig $configuration;
    private ?string $type;
    /** @var Future<null>|null */
    private ?Future $initialization = null;

    /**
     * @param array<string, mixed>|null $filter
     * @param list<array{name: string, type: string, access: string}> $accessControlList
     */
    public function __construct(
        string $name,
        private readonly BedrockKnowledgeBaseConfig $connection,
        bool $writable = false,
        private readonly ?string $scope = null,
        private readonly ?array $filter = null,
        private readonly ?float $minScore = null,
        private readonly ?float $maxScore = null,
        private readonly array $accessControlList = [],
        ?string $description = null,
        ?int $maxSearchResults = null,
    ) {
        if ($minScore !== null && $maxScore !== null) {
            throw new \InvalidArgumentException('Minimum and maximum memory scores are mutually exclusive.');
        }
        if (
            $writable && ($connection->dataSourceId === null || $connection->dataSourceId === '' ||
            !in_array($connection->dataSourceType, ['CUSTOM', 'S3'], true))
        ) {
            throw new \InvalidArgumentException('Writable knowledge base requires a CUSTOM or S3 data source and id.');
        }
        if ($writable && $connection->dataSourceType === 'S3' && ($connection->s3Bucket === null || $connection->s3Bucket === '')) {
            throw new \InvalidArgumentException('S3 knowledge base ingestion requires a bucket.');
        }
        $this->configuration = new MemoryStoreConfig($name, $description, $maxSearchResults, $writable);
        $this->type = $connection->knowledgeBaseType;
    }

    public function config(): MemoryStoreConfig
    {
        return $this->configuration;
    }

    public function initialize(): void
    {
        if ($this->type !== null) {
            return;
        }
        if ($this->initialization !== null) {
            $this->initialization->await(CancellationScope::current());
            return;
        }

        /** @var DeferredFuture<null> $initialization */
        $initialization = new DeferredFuture();
        $this->initialization = $initialization->getFuture()->ignore();
        try {
            $response = $this->connection->client->json(
                $this->agentEndpoint(),
                'GET',
                '/knowledgebases/' . rawurlencode($this->connection->knowledgeBaseId)
            );
            $type = $response['knowledgeBase']['knowledgeBaseConfiguration']['type'] ?? null;
            if (!is_string($type) || $type === '') {
                throw new \UnexpectedValueException('Knowledge base response did not contain a type.');
            }
            $this->type = $type;
            $initialization->complete(null);
        } catch (\Throwable $error) {
            $initialization->error($error);
            throw $error;
        } finally {
            $this->initialization = null;
        }
    }

    /** @return list<MemoryEntry> */
    public function search(string $query, ?SearchOptions $options = null): array
    {
        $this->initialize();
        $search = ['numberOfResults' => ($options ?? new SearchOptions())->maxSearchResults ??
            $this->configuration->maxSearchResults ?? 3];
        $filter = $this->filter;
        if (($filter === null || $filter === []) && $this->scope !== null && $this->scope !== '') {
            $filter = ['equals' => ['key' => $this->connection->scopeMetadataKey, 'value' => $this->scope]];
        }
        if ($filter !== null && $filter !== []) {
            $search['filter'] = $filter;
        }
        $response = $this->connection->client->json(
            $this->runtimeEndpoint(),
            'POST',
            '/knowledgebases/' . rawurlencode($this->connection->knowledgeBaseId) . '/retrieve',
            [
                'retrievalQuery' => ['text' => $query],
                'retrievalConfiguration' => [
                    $this->type === 'MANAGED' ? 'managedSearchConfiguration' : 'vectorSearchConfiguration' => $search,
                ],
            ]
        );
        $results = $response['retrievalResults'] ?? [];
        if (!is_array($results)) {
            throw new \UnexpectedValueException('Knowledge base retrieval results must be a list.');
        }
        $entries = [];
        foreach ($results as $result) {
            if (!is_array($result)) {
                continue;
            }
            $score = $result['score'] ?? null;
            if (
                (is_int($score) || is_float($score)) &&
                (($this->minScore !== null && $score < $this->minScore) ||
                ($this->maxScore !== null && $score > $this->maxScore))
            ) {
                continue;
            }
            $metadata = $result['metadata'] ?? [];
            $metadata = is_array($metadata) ? $metadata : [];
            if (isset($result['location'])) {
                $metadata['_source_location'] = $result['location'];
            }
            if ($score !== null) {
                $metadata['_relevance_score'] = $score;
            }
            $content = $result['content']['text'] ?? '';
            if (!is_string($content)) {
                continue;
            }
            foreach (array_keys($metadata) as $key) {
                if (!is_string($key)) {
                    throw new \UnexpectedValueException('Knowledge base metadata keys must be strings.');
                }
            }
            $entries[] = new MemoryEntry($content, metadata: $metadata);
        }

        return $entries;
    }

    /** @param array<string, mixed>|null $metadata */
    public function add(string $content, ?array $metadata = null): string
    {
        if (!$this->configuration->writable || trim($content) === '') {
            throw new \InvalidArgumentException('Knowledge base must be writable and content must not be empty.');
        }
        $token = Identifier::uuid7();
        $id = $token;
        $attributes = $this->attributes($metadata ?? []);
        if ($this->connection->dataSourceType === 'S3') {
            [$id, $document] = $this->uploadS3($id, $content, $attributes);
        } else {
            if ($this->accessControlList !== [] && $attributes === []) {
                throw new \InvalidArgumentException('Inline ACL requires at least one metadata attribute.');
            }
            $document = ['content' => ['dataSourceType' => 'CUSTOM', 'custom' => [
                'customDocumentIdentifier' => ['id' => $id], 'sourceType' => 'IN_LINE',
                'inlineContent' => ['type' => 'TEXT', 'textContent' => ['data' => $content]],
            ]]];
            if ($attributes !== []) {
                $document['metadata'] = ['type' => 'IN_LINE_ATTRIBUTE', 'inlineAttributes' => $attributes];
                if ($this->accessControlList !== []) {
                    $document['metadata']['accessControlList'] = $this->accessControlList;
                }
            }
        }
        try {
            $this->connection->client->json(
                $this->agentEndpoint(),
                'PUT',
                '/knowledgebases/' . rawurlencode($this->connection->knowledgeBaseId) . '/datasources/' .
                rawurlencode($this->connection->dataSourceId ?? '') . '/documents',
                ['clientToken' => $token, 'documents' => [$document]]
            );
        } catch (RequestException $error) {
            if ($this->missingAccessControlList($error)) {
                throw new \InvalidArgumentException('Set accessControlList to write to an ACL-enabled data source.', previous: $error);
            }
            throw $error;
        }

        return $id;
    }

    private function missingAccessControlList(RequestException $error): bool
    {
        $response = $error->getResponse();
        if ($this->accessControlList !== [] || $response === null || $response->getStatusCode() !== 400) {
            return false;
        }
        $body = json_decode((string) $response->getBody(), true);
        $type = $response->getHeaderLine('x-amzn-errortype') ?: ($body['__type'] ?? '');
        $message = $body['message'] ?? $body['Message'] ?? '';

        return is_string($type) && str_contains($type, 'ValidationException') &&
            is_string($message) && stripos($message, 'accessControlList') !== false;
    }

    /**
     * @param array<string, mixed> $metadata
     * @return list<array{key: string, value: array<string, mixed>}>
     */
    private function attributes(array $metadata): array
    {
        $attributes = [];
        if ($this->scope !== null && $this->scope !== '') {
            $attributes[] = ['key' => $this->connection->scopeMetadataKey,
                'value' => ['type' => 'STRING', 'stringValue' => $this->scope]];
            unset($metadata[$this->connection->scopeMetadataKey]);
        }
        foreach ($metadata as $key => $value) {
            $attribute = match (true) {
                is_string($value) => ['type' => 'STRING', 'stringValue' => $value],
                is_bool($value) => ['type' => 'BOOLEAN', 'booleanValue' => $value],
                is_int($value), is_float($value) => ['type' => 'NUMBER', 'numberValue' => $value],
                is_array($value) && array_is_list($value) &&
                    count(array_filter($value, is_string(...))) === count($value) =>
                        ['type' => 'STRING_LIST', 'stringListValue' => $value],
                default => null,
            };
            if ($attribute !== null) {
                $attributes[] = ['key' => $key, 'value' => $attribute];
            }
        }

        return $attributes;
    }

    /**
     * @param list<array{key: string, value: array<string, mixed>}> $attributes
     * @return array{string, array<string, mixed>}
     */
    private function uploadS3(string $id, string $content, array $attributes): array
    {
        $bucket = $this->connection->s3Bucket ?? '';
        $key = rtrim($this->connection->s3Prefix, '/') . '/' . $id . '.txt';
        $uri = 's3://' . $bucket . '/' . $key;
        $origin = new Uri(AwsServiceEndpoint::forRegion('s3', $this->connection->client->region()));
        $path = '/' . implode('/', array_map(rawurlencode(...), explode('/', $key)));
        if (str_contains($bucket, '.')) {
            $path = '/' . rawurlencode($bucket) . $path;
        } else {
            $origin = $origin->withHost($bucket . '.' . $origin->getHost());
        }
        $endpoint = (string) $origin;
        $this->connection->client->request('s3', $endpoint, 'PUT', $path, $content, 'text/plain; charset=utf-8');
        $document = ['content' => ['dataSourceType' => 'S3', 's3' => ['s3Location' => ['uri' => $uri]]]];
        if ($attributes !== [] || $this->accessControlList !== []) {
            $sidecarAttributes = [];
            foreach ($attributes as $attribute) {
                $sidecarAttributes[$attribute['key']] = ['value' => $attribute['value'], 'includeForEmbedding' => false];
            }
            $sidecar = ['metadataAttributes' => (object) $sidecarAttributes];
            if ($this->accessControlList !== []) {
                $sidecar['accessControlList'] = array_map(static fn(array $entry): array => [
                    'Name' => $entry['name'], 'Type' => $entry['type'], 'Access' => $entry['access'],
                ], $this->accessControlList);
            }
            $this->connection->client->request('s3', $endpoint, 'PUT', $path . '.metadata.json', Json::encode($sidecar), 'application/json');
            $document['metadata'] = ['type' => 'S3_LOCATION', 's3Location' => ['uri' => $uri . '.metadata.json']];
        }

        return [$uri, $document];
    }

    private function runtimeEndpoint(): string
    {
        return $this->connection->runtimeEndpoint ??
            (getenv('AWS_ENDPOINT_URL_BEDROCK_AGENT_RUNTIME') ?: getenv('AWS_ENDPOINT_URL')
                ?: AwsServiceEndpoint::forRegion('bedrock-agent-runtime', $this->connection->client->region()));
    }

    private function agentEndpoint(): string
    {
        return $this->connection->agentEndpoint ??
            (getenv('AWS_ENDPOINT_URL_BEDROCK_AGENT') ?: getenv('AWS_ENDPOINT_URL')
                ?: AwsServiceEndpoint::forRegion('bedrock-agent', $this->connection->client->region()));
    }
}
