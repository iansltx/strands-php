<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Generator;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

final readonly class HttpRequestTool implements Tool
{
    public function __construct(private ClientInterface $client = new Client())
    {
    }

    public function name(): string
    {
        return 'http_request';
    }

    public function description(): string
    {
        return 'Perform an HTTP request and return status, headers, and body.';
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec($this->name(), $this->description(), [
            'type' => 'object',
            'required' => ['url'],
            'properties' => [
                'url' => ['type' => 'string'],
                'method' => ['type' => 'string'],
                'headers' => ['type' => 'object'],
                'body' => ['type' => ['string', 'object', 'array', 'null']],
            ],
        ]);
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        yield from [];
        $input = is_array($context->toolUse->input) ? $context->toolUse->input : [];
        $url = (string) ($input['url'] ?? '');
        if ($url === '') {
            return new ToolResultBlock($context->toolUse->toolUseId, 'error', [new TextBlock('Error: url is required.')]);
        }

        $method = strtoupper((string) ($input['method'] ?? 'GET'));
        $options = ['http_errors' => false];
        if (isset($input['headers']) && is_array($input['headers'])) {
            $options['headers'] = $input['headers'];
        }
        if (array_key_exists('body', $input) && $input['body'] !== null) {
            if (is_array($input['body'])) {
                $options['json'] = $input['body'];
            } else {
                $options['body'] = (string) $input['body'];
            }
        }

        $response = $this->client->request($method, $url, $options);

        return new ToolResultBlock($context->toolUse->toolUseId, 'success', [new JsonBlock([
            'status' => $response->getStatusCode(),
            'headers' => $response->getHeaders(),
            'body' => (string) $response->getBody(),
        ])]);
    }
}
