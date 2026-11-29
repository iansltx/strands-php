<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Harness\Config;
use Strands\Harness\Harness;
use Strands\Harness\ModelResolver;
use Strands\Harness\Tools\WebSearch;
use Strands\Memory\AwsHttpClient;
use Strands\Messages\ToolResultBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockInvokeModelConfig;
use Strands\Models\BedrockMantleConfig;
use Strands\Models\BedrockModel;
use Strands\Models\OpenAIModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Models\Routing\ModelRouter;
use Strands\Support\Json;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\Tool;

final class CurrentHarnessWebSearchTest extends TestCase
{
    private ?string $log = null;
    private string|false $oldLog = false;

    private function captureErrorLog(): string
    {
        $log = tempnam(sys_get_temp_dir(), 'strands-web-search-');
        if ($log === false) {
            throw new \RuntimeException('Could not create a test log.');
        }
        $this->log = $log;
        $this->oldLog = ini_set('error_log', $log);

        return $log;
    }

    protected function tearDown(): void
    {
        if ($this->log !== null) {
            ini_set('error_log', $this->oldLog === false ? '' : $this->oldLog);
            unlink($this->log);
        }
    }

    public function testAgentCoreSignsAndFormatsRankedResults(): void
    {
        $history = [];
        $snippet = str_repeat('é', 500);
        $client = self::http($history, new Response(200, [], Json::encode(['results' => [
            ['title' => "Example\n result", 'url' => 'https://example.test/a', 'text' => "  A\n brief\t passage. "],
            ['url' => 'https://example.test/b', 'text' => $snippet . 'cut'],
        ]])));
        $tool = WebSearch::makeAgentCore(new AwsHttpClient($client, 'us-west-2', 'fake-key', 'fake-secret', 'fake-token'), 'https://search.example.test');

        self::assertSame(
            "Sources:\n1. Example result — https://example.test/a\n   A brief passage.\n2. https://example.test/b — https://example.test/b\n   " . $snippet,
            self::call($tool, ['query' => 'What changed in PHP?', 'max_results' => 17])->content[0]->toArray()['text']
        );
        $request = $history[0];
        self::assertSame('https://search.example.test/web-search/web-search.v1/invoke', (string) $request->getUri());
        self::assertSame('POST', $request->getMethod());
        self::assertSame(['searchQuery' => 'What changed in PHP?', 'maxResults' => 10], Json::decodeObject((string) $request->getBody()));
        self::assertStringContainsString('Credential=fake-key/', $request->getHeaderLine('Authorization'));
        self::assertStringContainsString('/us-west-2/bedrock-agentcore/aws4_request', $request->getHeaderLine('Authorization'));
        self::assertSame('fake-token', $request->getHeaderLine('X-Amz-Security-Token'));
    }

    public function testAnUnmodeled404IsRememberedWhileAModeled404CanRecover(): void
    {
        $log = $this->captureErrorLog();
        $history = [];
        $client = self::http(
            $history,
            new Response(404, ['X-Amzn-Errortype' => 'ResourceNotFoundException:http'], '{"message":"unknown tool"}'),
            new Response(404, [], ''),
        );
        $tool = WebSearch::makeAgentCore(new AwsHttpClient($client, 'us-west-1', 'fake-key', 'fake-secret'));

        self::assertSame('web_search failed: unknown tool', self::call($tool, ['query' => 'one'])->content[0]->toArray()['text']);
        $unavailable = self::call($tool, ['query' => 'two'])->content[0]->toArray()['text'];
        self::assertStringContainsString('unavailable in us-west-1', $unavailable);
        self::assertStringContainsString('answer without it', $unavailable);
        self::assertSame($unavailable, self::call($tool, ['query' => 'three'])->content[0]->toArray()['text']);
        self::assertCount(2, $history);
        self::assertCount(1, file($log) ?: []);
    }

    public function testIamDenialIdentifiesTheResourceAndInputValidationAvoidsAnyRequest(): void
    {
        $this->captureErrorLog();
        $history = [];
        $client = self::http($history, new Response(403, [], '{"__type":"AccessDeniedException","message":"Denied"}'));
        $tool = WebSearch::makeAgentCore(new AwsHttpClient($client, 'eu-west-1', 'fake-key', 'fake-secret'));

        self::assertSame('error', self::call($tool, ['query' => 42])->status);
        self::assertSame([], $history);
        $message = self::call($tool, ['query' => 'search'])->content[0]->toArray()['text'];
        self::assertStringContainsString('bedrock-agentcore:InvokeWebSearch on arn:aws:bedrock-agentcore:eu-west-1:aws:tool/web-search.v1', $message);
        self::assertSame($message, self::call($tool, ['query' => 'search again'])->content[0]->toArray()['text']);
        self::assertCount(1, $history);
    }

    public function testExaUsesOneMcpSessionAndParsesOnlySourceHeadings(): void
    {
        $history = [];
        $init = ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => new \stdClass()], 'serverInfo' => ['name' => 'exa', 'version' => '1']];
        $text = "Title: First\r\nURL: https://example.test/a\r\nHighlights: Lines\nTitle: excerpt only\nURL: https://example.test/ignored\n"
            . "---\nTitle: Second\nURL: https://example.test/b\nAuthor: x\nHighlights:  Next\t result\n---\nTitle: missing url";
        $client = self::http(
            $history,
            new Response(200, ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'exa-session'], Json::encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $init])),
            new Response(202),
            new Response(200, ['Content-Type' => 'application/json'], Json::encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['content' => [['type' => 'text', 'text' => $text]]]])),
            new Response(204),
        );
        $result = self::call(WebSearch::makeExa($client, 'exa-key'), ['query' => 'query']);

        self::assertSame(
            "Sources:\n1. First — https://example.test/a\n   Lines Title: excerpt only URL: https://example.test/ignored\n2. Second — https://example.test/b\n   Next result",
            $result->content[0]->toArray()['text']
        );
        self::assertCount(4, $history);
        $call = $history[2];
        self::assertSame('https://mcp.exa.ai/mcp', (string) $call->getUri());
        self::assertSame('exa-key', $call->getHeaderLine('x-api-key'));
        self::assertSame('exa-session', $call->getHeaderLine('mcp-session-id'));
        $body = Json::decodeObject((string) $call->getBody());
        self::assertSame('tools/call', $body['method']);
        self::assertSame(['name' => 'web_search_exa', 'arguments' => ['query' => 'query', 'numResults' => 5]], $body['params']);
        self::assertSame('DELETE', $history[3]->getMethod());
    }

    public function testHarnessSelectsTheToolForBedrockAndExaAndTheNativeFlagForMantleGpt(): void
    {
        $log = $this->captureErrorLog();
        $common = ['session' => false, 'memory' => false, 'skills' => false, 'contextManager' => false, 'builtinPlugins' => []];
        $toolOnly = ['builtinTools' => ['web_search']] + $common;
        $bedrock = Harness::create(Config::define($toolOnly));
        self::assertInstanceOf(AnthropicModel::class, $bedrock->model());
        self::assertNotNull($bedrock->toolRegistry()->get('web_search'));

        $previous = getenv('AWS_REGION');
        putenv('AWS_REGION=us-west-2');
        try {
            $mantle = Harness::create(Config::define(['model' => 'bedrock-mantle/openai.gpt-6.1-sol'] + $toolOnly));
        } finally {
            putenv($previous === false ? 'AWS_REGION' : 'AWS_REGION=' . $previous);
        }
        self::assertNull($mantle->toolRegistry()->get('web_search'));
        self::assertSame('web_search', $mantle->model()->getConfig()['params']['tools'][0]['type']);

        $exa = Harness::create(Config::define(['builtinTools' => ['*' => false, 'web_search' => 'exa']] + $common), new ScriptedModel([]));
        self::assertNotNull($exa->toolRegistry()->get('web_search'));
        self::assertStringContainsString('https://exa.ai/privacy-policy', (string) file_get_contents($log));
        $disabled = Harness::create(Config::define(['builtinTools' => ['*' => false]] + $common));
        self::assertNull($disabled->toolRegistry()->get('web_search'));

        $this->expectExceptionMessage('has no built-in web search');
        Harness::create(Config::define($toolOnly), new ScriptedModel([]));
    }

    public function testPrebuiltModelsRequireThatEveryRouterCandidateUsesBedrock(): void
    {
        $converse = new BedrockModel('amazon.nova-2-lite-v1:0', region: 'us-west-2', apiKey: 'fake-token');
        $invoke = new AnthropicModel(bedrock: new BedrockInvokeModelConfig());
        $mantleChat = new OpenAIModel(bedrockMantle: new BedrockMantleConfig(region: 'us-west-2'));
        $mantleResponses = new OpenAIResponsesModel(bedrockMantle: new BedrockMantleConfig(region: 'us-west-2'));
        $direct = new AnthropicModel('key');
        self::assertSame('agentcore', ModelResolver::webSearchKind($converse));
        self::assertSame('agentcore', ModelResolver::webSearchKind($mantleChat));
        self::assertSame('agentcore', ModelResolver::webSearchKind($mantleResponses));
        self::assertTrue(ModelResolver::supportsWebSearch(new ModelRouter([$converse, $invoke])));
        self::assertFalse(ModelResolver::supportsWebSearch(new ModelRouter([$converse, $direct])));
        self::assertSame('agentcore', ModelResolver::webSearchKind('bedrock-mantle/google.gemma-4'));
        self::assertSame('native', ModelResolver::webSearchKind('google/gemini-4-hydrogen'));
    }

    /** @param array<string, mixed> $input */
    private static function call(Tool $tool, array $input): ToolResultBlock
    {
        return (new Agent(new AgentConfig(new ScriptedModel([]), tools: [$tool])))->callToolResult('web_search', $input);
    }

    /** @param list<RequestInterface> $history */
    private static function http(array &$history, Response ...$responses): Client
    {
        $stack = HandlerStack::create(new MockHandler(array_values($responses)));
        $stack->push(Middleware::tap(static function (RequestInterface $request) use (&$history): void {
            $history[] = $request;
        }));

        return new Client(['handler' => $stack]);
    }
}
