<?php

/**
 * Derived from harness-py/src/strands_harness/tools/web_search.py (Apache-2.0).
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 */

declare(strict_types=1);

namespace Strands\Harness\Tools;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Strands\Agent\CancellationSignal;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpCancellationToken;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\TransportMcpClient;
use Strands\Memory\AwsHttpClient;
use Strands\Messages\TextBlock;
use Strands\Models\CooperativeHttpHandler;
use Strands\Support\Json;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;

/** @phpstan-type SearchResult array{title: string, url: string, snippet: string} */
final class WebSearch
{
    private const string AGENTCORE_ID = 'web-search.v1';
    private const string EXA_ENDPOINT = 'https://mcp.exa.ai/mcp';
    private const int TIMEOUT = 30;
    private const int MAX_RESULTS = 10;

    private ?string $unavailable = null;

    private function __construct(private ?AwsHttpClient $aws, private readonly ?string $endpoint)
    {
    }

    public static function makeAgentCore(?AwsHttpClient $aws = null, ?string $endpoint = null): Tool
    {
        $backend = new self($aws, $endpoint);

        return self::tool($backend->searchAgentCore(...));
    }

    /** @return list<SearchResult> */
    private function searchAgentCore(string $query, int $limit): array
    {
        if ($this->unavailable !== null) {
            throw new \RuntimeException($this->unavailable);
        }
        $aws = $this->aws ??= self::agentCoreClient();
        $region = $aws->region();
        $target = $this->endpoint ?? (getenv('AWS_ENDPOINT_URL_BEDROCK_AGENTCORE') ?: getenv('AWS_ENDPOINT_URL')
            ?: 'https://bedrock-agentcore.' . $region . '.amazonaws.com');
        try {
            $response = $aws->request(
                'bedrock-agentcore',
                $target,
                'POST',
                '/web-search/' . self::AGENTCORE_ID . '/invoke',
                Json::encode(['searchQuery' => $query, 'maxResults' => $limit]),
                'application/json',
            );
        } catch (RequestException $error) {
            $response = $error->getResponse();
            if ($response === null) {
                throw $error;
            }
        } catch (\InvalidArgumentException $error) {
            if ($error->getMessage() !== 'AWS credentials must be passed or set in the environment.') {
                throw $error;
            }
            throw $this->permanentError('AgentCore web search needs AWS credentials for SigV4. A Bedrock API key does not authorize it.');
        }

        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();
        if ($status >= 400) {
            $error = json_decode($raw, true);
            $type = $response->getHeaderLine('X-Amzn-Errortype') ?: ($error['__type'] ?? $error['code'] ?? '');
            $type = is_string($type) ? (preg_split('/[#:]/', $type) ?: []) : [];
            $message = $error['message'] ?? $error['Message'] ?? null;
            $message = is_string($message) && $message !== '' ? $message : 'HTTP ' . $status;
            if ($status === 404 && !in_array('ResourceNotFoundException', $type, true)) {
                throw $this->permanentError('AgentCore web search is unavailable in ' . $region . ' (' . $message . ').');
            }
            if (in_array('AccessDeniedException', $type, true)) {
                $resource = 'arn:aws:bedrock-agentcore:' . $region . ':aws:tool/' . self::AGENTCORE_ID;
                throw $this->permanentError($message . ' (the caller needs bedrock-agentcore:InvokeWebSearch on ' . $resource . ').');
            }

            throw new \RuntimeException($message);
        }

        $items = Json::decodeObject($raw)['results'] ?? [];
        $results = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $url = is_string($item['url'] ?? null) ? $item['url'] : '';
            $title = is_string($item['title'] ?? null) && $item['title'] !== '' ? $item['title'] : $url;
            $text = is_string($item['text'] ?? null) ? $item['text'] : '';
            $results[] = ['title' => $title, 'url' => $url, 'snippet' => self::snippet($text)];
        }

        return $results;
    }

    private static function agentCoreClient(): AwsHttpClient
    {
        $handler = HandlerStack::create(new CooperativeHttpHandler());
        $handler->push(Middleware::retry(static function (
            int $retries,
            RequestInterface $request,
            ?ResponseInterface $response = null,
            ?\Throwable $error = null,
        ): bool {
            return $retries < 1 && ($error instanceof ConnectException
                || in_array($response?->getStatusCode(), [429, 500, 502, 503, 504], true));
        }));

        return new AwsHttpClient(
            new Client(['handler' => $handler, 'timeout' => self::TIMEOUT, 'connect_timeout' => 10, 'read_timeout' => self::TIMEOUT]),
            getenv('AWS_REGION') ?: getenv('AWS_DEFAULT_REGION') ?: 'us-west-2',
        );
    }

    private function permanentError(string $reason): \RuntimeException
    {
        if ($this->unavailable === null) {
            error_log('web_search: ' . $reason);
            $this->unavailable = $reason . ' web_search is unavailable here; answer without it.';
        }

        return new \RuntimeException($this->unavailable);
    }

    public static function makeExa(
        ?ClientInterface $http = null,
        #[\SensitiveParameter] ?string $apiKey = null,
    ): Tool {
        return self::tool(static function (string $query, int $limit, ?CancellationSignal $signal) use ($http, $apiKey): array {
            $key = $apiKey ?? (getenv('EXA_API_KEY') ?: null);
            $client = new TransportMcpClient(new HttpMcpTransport(
                self::EXA_ENDPOINT,
                $http,
                headers: $key === null || $key === '' ? [] : ['x-api-key' => $key],
            ), new McpClientConfig(serverName: 'exa', useServerDiscovery: false));

            try {
                $client->initialize();
                $result = $client->callTool(
                    'web_search_exa',
                    ['query' => $query, 'numResults' => $limit],
                    cancellation: new McpCancellationToken($signal)
                );
                $text = implode("\n", array_map(
                    static fn (TextBlock $block): string => $block->text,
                    array_filter($result->content, static fn ($block): bool => $block instanceof TextBlock)
                ));
                if ($result->isError) {
                    throw new \RuntimeException($text !== '' ? $text : 'Exa reported an error.');
                }

                return self::parseExa($text);
            } catch (\Exception $error) {
                if ($key !== null && $key !== '') {
                    throw $error;
                }
                throw new \RuntimeException($error->getMessage() . " (Exa's keyless tier is rate limited. Set EXA_API_KEY to lift it.)", previous: $error);
            } finally {
                try {
                    $client->close();
                } catch (\Exception) {
                    // A failed session teardown does not discard a result.
                }
            }
        });
    }

    /** @return list<SearchResult> */
    private static function parseExa(string $text): array
    {
        $results = [];
        foreach (preg_split('/^---[ \t\r]*$/m', $text) ?: [] as $block) {
            if (preg_match('/\A\s*Title: ([^\r\n]*)\r?\nURL: (\S+)/', $block, $heading) !== 1) {
                continue;
            }
            $highlight = explode('Highlights:', $block, 2)[1] ?? '';
            $results[] = ['title' => self::oneLine($heading[1]), 'url' => $heading[2], 'snippet' => self::snippet($highlight)];
        }

        return $results;
    }

    private static function oneLine(string $value): string
    {
        return trim(preg_replace('/(*UCP)\s+/u', ' ', $value) ?? $value);
    }

    private static function snippet(string $text): string
    {
        return preg_match('/\A.{0,500}/us', self::oneLine($text), $matches) === 1 ? $matches[0] : '';
    }

    /** @param \Closure(string, int, ?CancellationSignal): list<SearchResult> $backend */
    private static function tool(\Closure $backend): Tool
    {
        return new FunctionTool(
            'web_search',
            'Search the web and return the top results as numbered sources with a short excerpt each.',
            ['type' => 'object', 'required' => ['query'], 'properties' => [
                'query' => ['type' => 'string', 'description' => 'What to search for. A descriptive sentence works better than bare keywords.'],
                'max_results' => ['type' => 'integer', 'description' => 'How many results to return, 1–10.', 'default' => 5],
            ]],
            static function (array $input, ToolContext $context) use ($backend): string {
                $query = $input['query'] ?? null;
                $limit = $input['max_results'] ?? 5;
                if (!is_string($query) || !is_int($limit)) {
                    throw new \InvalidArgumentException('Web search requires a query string and an optional integer result limit.');
                }
                try {
                    $results = $backend($query, max(1, min($limit, self::MAX_RESULTS)), $context->cancellationSignal);
                } catch (\Exception $error) {
                    return 'web_search failed: ' . ($error->getMessage() !== '' ? $error->getMessage() : $error::class);
                }
                if ($results === []) {
                    return 'No results.';
                }

                $lines = ['Sources:'];
                foreach ($results as $index => $result) {
                    $lines[] = ($index + 1) . '. ' . self::oneLine($result['title']) . ' — ' . $result['url'];
                    if ($result['snippet'] !== '') {
                        $lines[] = '   ' . $result['snippet'];
                    }
                }

                return implode("\n", $lines);
            },
        );
    }
}
