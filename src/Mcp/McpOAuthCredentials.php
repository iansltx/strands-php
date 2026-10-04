<?php

declare(strict_types=1);

namespace Strands\Mcp;

/**
 * OAuth client credentials for machine-to-machine (client_credentials grant)
 * authentication against a streamable HTTP MCP server.
 *
 * Scopes are advisory only: if the server advertises its own scopes (via the
 * `WWW-Authenticate` header or its protected-resource / authorization-server
 * metadata), the server's list is used instead and this value is ignored.
 */
final readonly class McpOAuthCredentials
{
    /** @param list<string> $scopes */
    public function __construct(
        public string $clientId,
        public string $clientSecret,
        public array $scopes = [],
    ) {
        if ($clientId === '') {
            throw new \InvalidArgumentException(
                'MCP OAuth credentials require a non-empty client id.',
            );
        }

        if ($clientSecret === '') {
            throw new \InvalidArgumentException(
                'MCP OAuth credentials require a non-empty client secret.',
            );
        }

        foreach ($scopes as $scope) {
            if (!is_string($scope) || $scope === '') {
                throw new \InvalidArgumentException(
                    'MCP OAuth scopes must be a list of non-empty strings.',
                );
            }
        }
    }

    /**
     * Build credentials from a decoded `auth` config entry.
     *
     * Error messages name only the offending keys, never their values, so
     * credentials cannot leak into logs.
     *
     * @param array<string, mixed> $auth
     */
    public static function fromArray(array $auth, string $serverName = ""): self
    {
        $prefix = $serverName === '' ? '' : sprintf("server '%s': ", $serverName);

        $missing = [];
        foreach (["client_id", "client_secret"] as $key) {
            if (!array_key_exists($key, $auth)) {
                $missing[] = $key;
            }
        }

        if ($missing !== []) {
            sort($missing);

            throw new \InvalidArgumentException(
                sprintf("%s'auth' is missing required keys: %s", $prefix, implode(', ', $missing)),
            );
        }

        $clientId = $auth["client_id"];
        $clientSecret = $auth["client_secret"];
        if (!is_string($clientId) || !is_string($clientSecret)) {
            throw new \InvalidArgumentException(
                sprintf(
                    "%s'auth' requires 'client_id' and 'client_secret' to be strings",
                    $prefix,
                ),
            );
        }

        $scopes = $auth["scopes"] ?? [];
        if (!is_array($scopes) || !array_is_list($scopes)) {
            throw new \InvalidArgumentException(
                sprintf("%s'auth' requires 'scopes' to be a list of strings", $prefix),
            );
        }

        foreach ($scopes as $scope) {
            if (!is_string($scope)) {
                throw new \InvalidArgumentException(
                    sprintf("%s'auth' requires 'scopes' to be a list of strings", $prefix),
                );
            }
        }

        /** @var list<string> $scopes */
        return new self($clientId, $clientSecret, $scopes);
    }

    /** Scopes joined with spaces, as the OAuth token request expects. */
    public function scopeString(): ?string
    {
        return $this->scopes === [] ? null : implode(' ', $this->scopes);
    }

    /** @return array<string, string> */
    public function toAuthorizationHeader(): array
    {
        return [
            'Authorization' => 'Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
        ];
    }
}
