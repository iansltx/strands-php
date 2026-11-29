<?php

declare(strict_types=1);

namespace Strands\Storage;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Strands\Memory\AwsHttpClient;
use Strands\Storage\Search\KeywordSearchStrategy;
use Strands\Storage\Search\RemovableSearchStrategy;
use Strands\Storage\Search\SearchStrategy;

final class S3Storage extends AbstractStorage implements ScopedStorage
{
    private readonly ClientInterface $client;
    private readonly string $region;
    private readonly string $accessKeyId;
    private readonly string $secretAccessKey;
    private readonly ?string $sessionToken;
    private readonly string $endpoint;
    private string $prefix;
    /** @var Closure(): \DateTimeInterface */
    private readonly Closure $clock;

    /** @param callable(): \DateTimeInterface|null $clock */
    public function __construct(
        private readonly string $bucket,
        string $prefix = '',
        ?string $region = null,
        ?string $accessKeyId = null,
        ?string $secretAccessKey = null,
        ?string $sessionToken = null,
        ?ClientInterface $client = null,
        ?string $endpoint = null,
        SearchStrategy $searchStrategy = new KeywordSearchStrategy(),
        ?callable $clock = null,
    ) {
        parent::__construct($searchStrategy);
        $this->region = $region ?? (getenv('AWS_REGION') ?: 'us-east-1');
        if ($bucket === '' || preg_match('/^[a-z0-9-]+$/D', $this->region) !== 1) {
            throw new StorageError('S3 requires a bucket and a valid AWS region.');
        }
        $this->accessKeyId = $accessKeyId ?? (getenv('AWS_ACCESS_KEY_ID') ?: '');
        $this->secretAccessKey = $secretAccessKey ?? (getenv('AWS_SECRET_ACCESS_KEY') ?: '');
        $this->sessionToken = $sessionToken ?? (getenv('AWS_SESSION_TOKEN') ?: null);
        if ($this->accessKeyId === '' || $this->secretAccessKey === '') {
            throw new StorageError('S3 requires AWS credentials in constructor arguments or environment variables.');
        }
        $this->endpoint = rtrim($endpoint ?? 'https://s3.' . $this->region . '.amazonaws.com', '/');
        if (!is_string(parse_url($this->endpoint, PHP_URL_HOST))) {
            throw new StorageError('Invalid S3 endpoint.');
        }
        $prefix = rtrim(StorageKey::prefix($prefix), '/');
        $this->prefix = $prefix === '' ? '' : $prefix . '/';
        $this->client = $client ?? new Client();
        $this->clock = Closure::fromCallable($clock ?? static fn(): \DateTimeImmutable => new \DateTimeImmutable('now'));
    }

    public function write(string $key, string $data): void
    {
        $key = StorageKey::normalize($key);
        $this->request('PUT', $this->objectPath($key), body: $data);
        $this->searchStrategy->index($this, $key, $data);
    }

    public function read(string $key): ?string
    {
        $response = $this->request('GET', $this->objectPath(StorageKey::normalize($key)), allowMissing: true);
        return $response->getStatusCode() === 404 ? null : (string) $response->getBody();
    }

    public function delete(string $key): void
    {
        $key = StorageKey::normalize($key);
        $this->request('DELETE', $this->objectPath($key), allowMissing: true);
        if ($this->searchStrategy instanceof RemovableSearchStrategy) {
            $this->searchStrategy->remove($this, $key);
        }
    }

    public function region(): string
    {
        return $this->region;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    /** @internal Share the regional AWS credentials and transport with derived indexes. */
    public function awsClient(): AwsHttpClient
    {
        return new AwsHttpClient($this->client, $this->region, $this->accessKeyId, $this->secretAccessKey, $this->sessionToken);
    }

    /** @return list<string> */
    public function list(string $query = ''): array
    {
        $prefix = $this->prefix . StorageKey::prefix($query);
        $queryFields = ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => '1000'];
        $keys = [];
        $seen = [];
        do {
            $response = $this->request('GET', $this->bucketPath(), $queryFields);
            $previous = libxml_use_internal_errors(true);
            try {
                $xml = simplexml_load_string((string) $response->getBody(), \SimpleXMLElement::class, LIBXML_NONET);
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
            if ($xml === false) {
                throw new StorageError('Unable to parse S3 object listing.');
            }
            foreach ($xml->Contents as $content) {
                $key = (string) $content->Key;
                if (str_starts_with($key, $prefix) && !str_ends_with($key, '/')) {
                    $keys[] = substr($key, strlen($this->prefix));
                }
            }
            $truncated = (string) $xml->IsTruncated === 'true';
            if ($truncated) {
                $token = (string) $xml->NextContinuationToken;
                if ($token === '' || isset($seen[$token])) {
                    throw new StorageError('S3 returned an invalid pagination token.');
                }
                $seen[$token] = true;
                $queryFields['continuation-token'] = $token;
            }
        } while ($truncated);
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);

        return $keys;
    }

    public function scopedBackend(string $prefix): self
    {
        $prefix = rtrim(StorageKey::prefix($prefix), '/');
        $scoped = clone $this;
        $scoped->prefix = $this->prefix . ($prefix === '' ? '' : $prefix . '/');

        return $scoped;
    }

    /** @param array<string, string> $query */
    private function request(
        string $method,
        string $path,
        array $query = [],
        string $body = '',
        bool $allowMissing = false,
    ): ResponseInterface {
        $path = (string) parse_url($this->endpoint, PHP_URL_PATH) . $path;
        $host = (string) parse_url($this->endpoint, PHP_URL_HOST);
        $port = parse_url($this->endpoint, PHP_URL_PORT);
        $host .= $port === null ? '' : ':' . $port;
        $timestamp = \DateTimeImmutable::createFromInterface(($this->clock)())
            ->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $date = substr($timestamp, 0, 8);
        $headers = ['host' => $host, 'x-amz-content-sha256' => hash('sha256', $body), 'x-amz-date' => $timestamp];
        if ($this->sessionToken !== null) {
            $headers['x-amz-security-token'] = $this->sessionToken;
        }
        ksort($headers);
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= $name . ':' . trim($value) . "\n";
        }
        ksort($query);
        $canonicalQuery = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $signedHeaders = implode(';', array_keys($headers));
        $canonical = implode("\n", [$method, $path, $canonicalQuery, $lines, $signedHeaders, hash('sha256', $body)]);
        $scope = $date . '/' . $this->region . '/s3/aws4_request';
        $signingKey = hash_hmac('sha256', $date, 'AWS4' . $this->secretAccessKey, true);
        foreach ([$this->region, 's3', 'aws4_request'] as $value) {
            $signingKey = hash_hmac('sha256', $value, $signingKey, true);
        }
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $timestamp, $scope, hash('sha256', $canonical)]);
        $headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->accessKeyId . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . hash_hmac('sha256', $toSign, $signingKey);
        try {
            $response = $this->client->request($method, $this->endpoint . substr($path, strlen((string) parse_url($this->endpoint, PHP_URL_PATH))), [
                'headers' => $headers, 'query' => $query, 'body' => $body, 'http_errors' => false,
            ]);
        } catch (\Throwable $exception) {
            throw new StorageError('S3 storage request failed.', 0, $exception);
        }
        $status = $response->getStatusCode();
        if (($status < 200 || $status >= 300) && !($allowMissing && $status === 404)) {
            throw new StorageError('S3 storage request returned HTTP ' . $status . '.');
        }

        return $response;
    }

    private function bucketPath(): string
    {
        return '/' . rawurlencode($this->bucket);
    }

    private function objectPath(string $key): string
    {
        return $this->bucketPath() . '/' . implode('/', array_map('rawurlencode', explode('/', $this->prefix . $key)));
    }
}
