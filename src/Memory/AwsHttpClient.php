<?php

declare(strict_types=1);

namespace Strands\Memory;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Strands\Support\Json;

final readonly class AwsHttpClient
{
    private ClientInterface $client;
    private string $region;
    private string $accessKeyId;
    private string $secretAccessKey;
    private ?string $sessionToken;

    public function __construct(
        ?ClientInterface $client = null,
        ?string $region = null,
        ?string $accessKeyId = null,
        ?string $secretAccessKey = null,
        ?string $sessionToken = null,
    ) {
        $this->client = $client ?? new Client();
        $this->region = $region ?? (getenv('AWS_REGION') ?: getenv('AWS_DEFAULT_REGION') ?: 'us-east-1');
        $this->accessKeyId = $accessKeyId ?? (getenv('AWS_ACCESS_KEY_ID') ?: '');
        $this->secretAccessKey = $secretAccessKey ?? (getenv('AWS_SECRET_ACCESS_KEY') ?: '');
        $this->sessionToken = $sessionToken ?? (getenv('AWS_SESSION_TOKEN') ?: null);
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    public function json(string $endpoint, string $method, string $path, ?array $payload = null): array
    {
        $body = $payload === null ? '' : Json::encode($payload);
        $response = $this->request('bedrock', $endpoint, $method, $path, $body, 'application/json');

        return Json::decodeObject((string) $response->getBody());
    }

    public function region(): string
    {
        return $this->region;
    }

    /** @param array<string, string> $additionalHeaders */
    public function request(
        string $service,
        string $endpoint,
        string $method,
        string $path,
        string $body,
        string $contentType,
        array $additionalHeaders = [],
        bool $stream = false,
    ): ResponseInterface {
        if ($this->accessKeyId === '' || $this->secretAccessKey === '') {
            throw new \InvalidArgumentException('AWS credentials must be passed or set in the environment.');
        }
        $host = parse_url($endpoint, PHP_URL_HOST);
        if (!is_string($host)) {
            throw new \InvalidArgumentException('AWS endpoint must contain a host.');
        }
        $timestamp = gmdate('Ymd\THis\Z');
        $date = substr($timestamp, 0, 8);
        $headers = ['content-type' => $contentType, 'host' => $host, 'x-amz-date' => $timestamp,
            'x-amz-content-sha256' => hash('sha256', $body)];
        $headers += array_change_key_case($additionalHeaders);
        if ($this->sessionToken !== null) {
            $headers['x-amz-security-token'] = $this->sessionToken;
        }
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ':' . trim($value) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));
        $canonicalRequest = implode("\n", [$method, $path, '', $canonicalHeaders, $signedHeaders, hash('sha256', $body)]);
        $scope = $date . '/' . $this->region . '/' . $service . '/aws4_request';
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $timestamp, $scope, hash('sha256', $canonicalRequest)]);
        $key = hash_hmac('sha256', $date, 'AWS4' . $this->secretAccessKey, true);
        $key = hash_hmac('sha256', $this->region, $key, true);
        $key = hash_hmac('sha256', $service, $key, true);
        $key = hash_hmac('sha256', 'aws4_request', $key, true);
        $headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->accessKeyId . '/' . $scope .
            ', SignedHeaders=' . $signedHeaders . ', Signature=' . hash_hmac('sha256', $toSign, $key);

        return $this->client->request(
            $method,
            rtrim($endpoint, '/') . $path,
            ['headers' => $headers, 'body' => $body, 'stream' => $stream],
        );
    }
}
