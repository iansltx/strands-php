<?php

declare(strict_types=1);

namespace Strands\Models;

use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\Cache\MemoryCacheItemPool;
use Google\Auth\FetchAuthTokenInterface;
use Google\Auth\GetQuotaProjectInterface;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use Google\Auth\ProjectIdProviderInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\UriInterface;
use Strands\Exceptions\ConfigurationException;

/** @internal */
final class GeminiVertexEndpoint
{
    private const string SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

    private readonly ?string $apiKey;
    private readonly string $location;
    private readonly UriInterface $baseUri;
    private ?string $project;
    private ?FetchAuthTokenInterface $credentials;

    public function __construct(
        private readonly GeminiVertexConfig $config,
        private readonly ClientInterface $client,
        ?string $apiKey,
        ?string $environmentKey,
    ) {
        $environmentProject = getenv('GOOGLE_CLOUD_PROJECT') ?: null;
        $environmentLocation = getenv('GOOGLE_CLOUD_LOCATION') ?: null;
        $this->credentials = $config->credentials;
        if (
            $apiKey !== null && ($config->credentials !== null || $config->accessToken !== null
            || $config->project !== null || $config->location !== null)
        ) {
            throw new ConfigurationException('A Vertex AI API key uses express mode and cannot be combined with project or OAuth settings.');
        }
        $hasCloudConfig = $config->project !== null || $environmentProject !== null
            || $config->location !== null || $environmentLocation !== null
            || $config->accessToken !== null || $config->credentials !== null;
        $this->apiKey = $apiKey ?? ($hasCloudConfig ? null : $environmentKey);
        $this->project = $config->project ?? $environmentProject;
        $this->location = $this->apiKey !== null ? 'global' : ($config->location ?? $environmentLocation ?? 'global');
        if (preg_match('/\A[a-z0-9-]+\z/', $this->location) !== 1) {
            throw new ConfigurationException('Invalid Google Cloud location.');
        }

        $host = match ($this->location) {
            'global' => 'aiplatform.googleapis.com',
            'us', 'eu' => 'aiplatform.' . $this->location . '.rep.googleapis.com',
            default => $this->location . '-aiplatform.googleapis.com',
        };
        $clientUri = $client->getConfig('base_uri');
        $this->baseUri = new Uri($config->endpoint ?? (is_string($clientUri) || $clientUri instanceof UriInterface
            ? (string) $clientUri : 'https://' . $host));
    }

    public function requestUri(string $modelId, string $action, bool $sse): string
    {
        $resource = str_contains($modelId, '/') ? $modelId : 'publishers/google/models/' . rawurlencode($modelId);
        if ($this->apiKey === null && !str_starts_with($resource, 'projects/')) {
            $resource = 'projects/' . rawurlencode($this->project()) . '/locations/' . $this->location . '/' . $resource;
        }
        $uri = new Uri(ProviderBaseUri::appendPath($this->baseUri, 'v1/' . $resource . ':' . $action));

        return (string) ($sse ? Uri::withQueryValue($uri, 'alt', 'sse') : $uri);
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        if ($this->apiKey !== null) {
            return ['x-goog-api-key' => $this->apiKey];
        }
        if ($this->config->accessToken !== null) {
            return ['Authorization' => 'Bearer ' . $this->config->accessToken];
        }
        $configuredHeaders = $this->client->getConfig('headers');
        if (is_array($configuredHeaders) && array_key_exists('authorization', array_change_key_case($configuredHeaders))) {
            return [];
        }

        $credentials = $this->credentials();
        $response = $credentials->fetchAuthToken(HttpHandlerFactory::build($this->client, false));
        $token = $response['access_token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new ConfigurationException('Google Cloud credentials did not supply an access token.');
        }
        $headers = ['Authorization' => 'Bearer ' . $token];
        $quotaProject = $credentials instanceof GetQuotaProjectInterface ? $credentials->getQuotaProject() : null;
        if (is_string($quotaProject) && $quotaProject !== '') {
            $headers['x-goog-user-project'] = $quotaProject;
        }

        return $headers;
    }

    private function project(): string
    {
        if ($this->project === null && $this->config->accessToken === null) {
            $credentials = $this->credentials();
            if ($credentials instanceof ProjectIdProviderInterface) {
                try {
                    $project = $credentials->getProjectId(HttpHandlerFactory::build($this->client, false));
                    $this->project = is_string($project) ? $project : null;
                } catch (\RuntimeException) {
                }
            }
        }
        if ($this->project === null || $this->project === '') {
            throw new ConfigurationException('Vertex AI requires a Google Cloud project. Set GOOGLE_CLOUD_PROJECT or pass a project.');
        }

        return $this->project;
    }

    private function credentials(): FetchAuthTokenInterface
    {
        try {
            return $this->credentials ??= ApplicationDefaultCredentials::getCredentials(
                self::SCOPE,
                HttpHandlerFactory::build($this->client, false),
                cache: new MemoryCacheItemPool(),
            );
        } catch (\DomainException $error) {
            throw new ConfigurationException('Vertex AI requires Google Cloud Application Default Credentials or an access token.', 0, $error);
        }
    }
}
