<?php

declare(strict_types=1);

namespace Strands\Mcp;

use GuzzleHttp\ClientInterface;

final class SseMcpTransport extends HttpMcpTransport
{
    /** @param array<string, string> $headers */
    public function __construct(
        string $endpoint,
        ?ClientInterface $client = null,
        array $headers = [],
        int $timeoutSeconds = 30,
        ?McpOAuthCredentials $credentials = null,
    ) {
        parent::__construct(
            $endpoint,
            $client,
            $headers,
            $timeoutSeconds,
            'text/event-stream',
            $credentials,
        );
    }
}
