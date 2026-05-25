<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpResolvedServerConfig
{
    public function __construct(
        public string $name,
        public McpTransport $transport,
        public McpClientConfig $clientConfig,
        public bool $continueOnError = false,
    ) {
        if ($name === '') {
            throw new \InvalidArgumentException('MCP server config name must not be empty.');
        }
    }

    public function client(): TransportMcpClient
    {
        return new TransportMcpClient($this->transport, $this->clientConfig);
    }
}
