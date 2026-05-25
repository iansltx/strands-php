<?php

declare(strict_types=1);

namespace Strands\Mcp;

final readonly class McpClientEvent implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed>|null $result
     */
    public function __construct(
        public string $type,
        public string $serverName,
        public ?string $method = null,
        public array $params = [],
        public ?array $result = null,
        public ?\Throwable $exception = null,
        public ?float $durationMs = null,
    ) {
        if ($type === '') {
            throw new \InvalidArgumentException('MCP event type must not be empty.');
        }

        if ($serverName === '') {
            throw new \InvalidArgumentException('MCP event server name must not be empty.');
        }
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $data = [
            'type' => $this->type,
            'serverName' => $this->serverName,
        ];

        if ($this->method !== null) {
            $data['method'] = $this->method;
        }

        if ($this->params !== []) {
            $data['params'] = $this->params;
        }

        if ($this->result !== null) {
            $data['result'] = $this->result;
        }

        if ($this->exception !== null) {
            $data['exception'] = [
                'class' => $this->exception::class,
                'message' => $this->exception->getMessage(),
                'code' => $this->exception->getCode(),
            ];
        }

        if ($this->durationMs !== null) {
            $data['durationMs'] = $this->durationMs;
        }

        return $data;
    }
}
