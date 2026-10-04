<?php

declare(strict_types=1);

namespace Strands\Mcp;

use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Strands\Support\Json;

/**
 * OAuth client_credentials grant for machine-to-machine MCP authentication.
 *
 * The client_credentials grant re-authenticates with the stored secret whenever
 * the access token expires, so tokens only need to live as long as the client
 * instance and the storage here is process-lifetime. This mirrors the upstream
 * `_InMemoryTokenStorage` plus `ClientCredentialsOAuthProvider` pair.
 *
 * The token endpoint is discovered from the server's protected-resource
 * metadata, then its authorization-server metadata. A server's advertised
 * scopes take precedence over the configured ones, matching upstream.
 */
final class McpOAuthTokenProvider
{
    /** Refresh slightly early so an in-flight request never races expiry. */
    private const EXPIRY_SKEW_SECONDS = 30;

    private ?string $accessToken = null;

    private int $expiresAt = 0;

    /** @var list<array<string, mixed>>|null */
    private ?array $protectedResource = null;

    public function __construct(
        private readonly string $serverUrl,
        private readonly McpOAuthCredentials $credentials,
        private readonly ClientInterface $client,
    ) {
    }

    /**
     * Return the headers to merge into an MCP request.
     *
     * @return array<string, string>
     */
    public function authorizationHeaders(): array
    {
        return ['Authorization' => 'Bearer ' . $this->accessToken()];
    }

    private function accessToken(): string
    {
        if ($this->accessToken !== null && time() < $this->expiresAt) {
            return $this->accessToken;
        }

        return $this->requestToken();
    }

    private function requestToken(): string
    {
        $tokenEndpoint = $this->discoverTokenEndpoint();
        $body = [
            'grant_type' => 'client_credentials',
            'client_id' => $this->credentials->clientId,
            'client_secret' => $this->credentials->clientSecret,
        ];

        $scope = $this->discoverScope() ?? $this->credentials->scopeString();
        if ($scope !== null) {
            $body['scope'] = $scope;
        }

        $response = $this->client->request('POST', $tokenEndpoint, [
            'headers' => array_replace(
                [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                $this->credentials->toAuthorizationHeader(),
            ),
            'form_params' => $body,
            'http_errors' => false,
        ]);

        return $this->storeToken($response);
    }

    private function storeToken(ResponseInterface $response): string
    {
        if ($response->getStatusCode() >= 400) {
            throw new \RuntimeException(
                sprintf(
                    'MCP OAuth token request failed with status %d.',
                    $response->getStatusCode(),
                ),
            );
        }

        $payload = Json::decodeObject((string) $response->getBody());
        $token = $payload['access_token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new \UnexpectedValueException(
                'MCP OAuth token response did not include an access_token.',
            );
        }

        $expiresIn = $payload['expires_in'] ?? null;
        $lifetime = is_numeric($expiresIn) ? (int) $expiresIn : 0;

        $this->accessToken = $token;
        $this->expiresAt = $lifetime > 0
            ? time() + max(0, $lifetime - self::EXPIRY_SKEW_SECONDS)
            : PHP_INT_MAX;

        return $token;
    }

    private function discoverTokenEndpoint(): string
    {
        foreach ($this->protectedResourceMetadata() as $resource) {
            foreach ((array) ($resource["authorization_servers"] ?? []) as $server) {
                if (!is_string($server)) {
                    continue;
                }

                $metadata = $this->fetchJson(sprintf(
                    '%s/.well-known/oauth-authorization-server',
                    rtrim($server, '/'),
                ));
                $endpoint = $metadata['token_endpoint'] ?? null;
                if (is_string($endpoint) && $endpoint !== '') {
                    return $endpoint;
                }
            }
        }

        $metadata = $this->fetchJson(sprintf(
            '%s/.well-known/oauth-authorization-server',
            $this->baseUrl(),
        ));
        $endpoint = $metadata['token_endpoint'] ?? null;
        if (is_string($endpoint) && $endpoint !== '') {
            return $endpoint;
        }

        throw new \RuntimeException(
            'MCP OAuth authorization server metadata did not include a token_endpoint.',
        );
    }

    private function discoverScope(): ?string
    {
        foreach ($this->protectedResourceMetadata() as $resource) {
            $scopes = $resource['scopes_supported'] ?? null;
            if (!is_array($scopes) || $scopes === []) {
                continue;
            }

            $supported = array_values(array_filter($scopes, 'is_string'));
            if ($supported !== []) {
                return implode(' ', $supported);
            }
        }

        return null;
    }

    /**
     * Fetch and memoize the server's protected-resource metadata.
 *
 * Token-endpoint discovery and scope discovery both consult it, and the
 * document is static for the life of the client, so it is read once.
 *
 * @return list<array<string, mixed>>
 */
    private function protectedResourceMetadata(): array
    {
        if ($this->protectedResource !== null) {
            return $this->protectedResource;
        }

        $metadata = $this->fetchJson(sprintf(
            '%s/.well-known/oauth-protected-resource',
            $this->baseUrl(),
        ));

        // A protected-resource document is a single descriptor; the list shape
        // only appears when it advertises several authorization servers.
        $this->protectedResource = array_is_list($metadata) ? $metadata : [$metadata];

        return $this->protectedResource;
    }

    /** @return array<string, mixed> */
    private function fetchJson(string $url): array
    {
        try {
            $response = $this->client->request('GET', $url, [
                'headers' => ['Accept' => 'application/json'],
                'http_errors' => false,
            ]);
        } catch (\Throwable $exception) {
            throw new \RuntimeException(
                sprintf('MCP OAuth metadata request failed for %s.', $url),
                0,
                $exception,
            );
        }

        if ($response->getStatusCode() >= 400) {
            throw new \RuntimeException(
                sprintf(
                    'MCP OAuth metadata request failed with status %d.',
                    $response->getStatusCode(),
                ),
            );
        }

        return Json::decodeObject((string) $response->getBody());
    }

    private function baseUrl(): string
    {
        $parts = parse_url($this->serverUrl);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException(
                'MCP OAuth server URL must be an http:// or https:// URL.',
            );
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return sprintf('%s://%s%s', $parts['scheme'], $parts['host'], $port);
    }
}
