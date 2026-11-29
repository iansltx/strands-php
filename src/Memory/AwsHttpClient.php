<?php

declare(strict_types=1);

namespace Strands\Memory;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Message\ResponseInterface;
use Strands\Models\CooperativeHttpHandler;
use Strands\Support\AwsCredentialProvider;
use Strands\Support\AwsSignatureV4;
use Strands\Support\Json;

final readonly class AwsHttpClient
{
    private ClientInterface $client;
    private string $region;
    private AwsCredentialProvider $credentials;

    public function __construct(
        ?ClientInterface $client = null,
        ?string $region = null,
        #[\SensitiveParameter] ?string $accessKeyId = null,
        #[\SensitiveParameter] ?string $secretAccessKey = null,
        #[\SensitiveParameter] ?string $sessionToken = null,
        ?AwsCredentialProvider $credentials = null,
    ) {
        $this->client = $client ?? new Client(['handler' => HandlerStack::create(new CooperativeHttpHandler())]);
        $this->region = AwsCredentialProvider::region($region, 'us-east-1');
        $this->credentials = $credentials ?? new AwsCredentialProvider($accessKeyId, $secretAccessKey, $sessionToken, $this->region);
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
        $request = new Request($method, rtrim($endpoint, '/') . $path, ['content-type' => $contentType] + array_change_key_case($additionalHeaders), $body);
        $signer = new AwsSignatureV4($service, $this->region, credentials: $this->credentials);

        return $this->client->send($signer->sign($request), ['allow_redirects' => false, 'stream' => $stream]);
    }
}
