<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\CancellationSignal;
use Strands\Agent\StateStore;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpConfigLoader;
use Strands\Mcp\McpInputRequiredRoundsExceededException;
use Strands\Mcp\McpProgress;
use Strands\Mcp\McpProgressHandler;
use Strands\Mcp\McpTool;
use Strands\Mcp\McpToolAdapter;
use Strands\Mcp\StdioMcpTransport;
use Strands\Mcp\TransportMcpClient;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\NotifyingMcpTransport;
use Strands\Tests\Fixtures\RecordingMcpTransport;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\ToolContext;

final class CurrentMcpConnectionTest extends TestCase
{
    public function testDiscoveryIsDefaultAndDoesNotSendLegacyInitializedNotification(): void
    {
        $transport = new RecordingMcpTransport(['server/discover' => [
            'protocolVersion' => '2026-07-28',
            'instructions' => 'Modern server',
            'capabilities' => ['tools' => []],
        ]]);
        $client = new TransportMcpClient($transport);

        self::assertSame('Modern server', $client->start()->serverInstructions());
        self::assertSame($client->initializeResult(), $client->initialize());
        self::assertSame(['server/discover'], array_column($transport->requests, 'method'));
        self::assertSame([], $transport->notifications);
    }

    public function testMethodNotFoundFallsBackOnSameHttpTransport(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], Json::encode([
                'jsonrpc' => '2.0', 'id' => 1,
                'error' => ['code' => -32601, 'message' => 'Method not found'],
            ])),
            new Response(200, [], Json::encode([
                'jsonrpc' => '2.0', 'id' => 2,
                'result' => ['protocolVersion' => '2025-11-25', 'instructions' => 'Legacy'],
            ])),
            new Response(202),
        ]));
        $stack->push(Middleware::history($history));
        $client = new TransportMcpClient(new HttpMcpTransport(
            'https://mcp.example.test',
            new Client(['handler' => $stack]),
        ));

        self::assertSame('Legacy', $client->initialize()->instructions);
        self::assertIsArray($history);
        $requests = array_map(
            static fn (array $entry): array => Json::decodeObject((string) $entry['request']->getBody()),
            $history,
        );
        self::assertSame(['server/discover', 'initialize', 'notifications/initialized'], array_column($requests, 'method'));
        self::assertSame('2025-11-25', $requests[1]['params']['protocolVersion']);
    }

    public function testUnrelatedProbeErrorIsNotSilentlyRetriedAsLegacy(): void
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], Json::encode([
            'jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32603, 'message' => 'Internal error'],
        ]))]));
        $client = new TransportMcpClient(new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => $stack])));

        $this->expectException(\Strands\Mcp\McpProtocolException::class);
        $this->expectExceptionMessage('Internal error');
        $client->initialize();
    }

    public function testExplicitDiscoveryOptOutPreservesLegacyParameters(): void
    {
        $transport = new RecordingMcpTransport(['initialize' => ['protocolVersion' => '2025-11-25']]);
        $config = new McpClientConfig(useServerDiscovery: false, capabilities: ['custom' => true]);
        (new TransportMcpClient($transport, $config))->initialize();

        self::assertSame([['method' => 'initialize', 'params' => $config->initializeParams()]], $transport->requests);
        self::assertSame('notifications/initialized', $transport->notifications[0]['method']);
    }

    public function testStdioExitDuringProbeRestartsCleanlyBeforeLegacyHandshake(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'mcp-probe-');
        self::assertNotFalse($log);
        $script = <<<'PHP'
        declare(strict_types=1);
        while (($header = fgets(STDIN)) !== false) {
            $length = (int) trim(substr($header, strlen('Content-Length:')));
            fgets(STDIN);
            $body = '';
            while (strlen($body) < $length) {
                $body .= fread(STDIN, $length - strlen($body));
            }
            $request = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            file_put_contents($argv[1], $request['method'] . ':' . getmypid() . "\n", FILE_APPEND);
            if ($request['method'] === 'server/discover') {
                exit(0);
            }
            if (!isset($request['id'])) {
                continue;
            }
            $result = $request['method'] === 'initialize'
                ? ['protocolVersion' => '2025-11-25', 'instructions' => 'Restarted legacy']
                : ['tools' => [['name' => 'lookup']]];
            $response = json_encode(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result], JSON_THROW_ON_ERROR);
            fwrite(STDOUT, 'Content-Length: ' . strlen($response) . "\r\n\r\n" . $response);
            fflush(STDOUT);
        }
        PHP;
        $transport = new StdioMcpTransport(PHP_BINARY, ['-r', $script, $log], timeoutSeconds: 2);
        $client = new TransportMcpClient($transport);
        try {
            self::assertSame('Restarted legacy', $client->initialize()->instructions);
            self::assertSame('lookup', $client->listTools()[0]->name);
            $lines = file($log, FILE_IGNORE_NEW_LINES);
            self::assertNotFalse($lines);
            self::assertCount(4, $lines);
            $entries = array_map(static fn (string $line): array => explode(':', $line), $lines);
            self::assertSame(
                ['server/discover', 'initialize', 'notifications/initialized', 'tools/list'],
                array_column($entries, 0),
            );
            self::assertNotSame($entries[0][1], $entries[1][1]);
            self::assertSame($entries[1][1], $entries[3][1]);
        } finally {
            $client->close();
            unlink($log);
        }
    }

    public function testStdioFallbackDoesNotRetryIndefinitelyWhenLegacyAlsoExits(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'mcp-exits-');
        self::assertNotFalse($log);
        $script = <<<'PHP'
        declare(strict_types=1);
        if (fgets(STDIN) !== false) {
            file_put_contents($argv[1], "attempt\n", FILE_APPEND);
        }
        PHP;
        $client = new TransportMcpClient(new StdioMcpTransport(PHP_BINARY, ['-r', $script, $log], timeoutSeconds: 2));
        try {
            $client->initialize();
            self::fail('Expected connection failure.');
        } catch (\Strands\Mcp\McpConnectionException) {
            self::assertFalse($client->isInitialized());
            $attempts = file($log);
            self::assertNotFalse($attempts);
            self::assertCount(2, $attempts);
        } finally {
            $client->close();
            unlink($log);
        }
    }

    public function testStateOnlyPollsWait50MillisecondsAndRemainBounded(): void
    {
        $transport = new NotifyingMcpTransport(['tools/call' => ['requestState' => 'waiting']]);
        $times = [];
        $transport->withOnRequest(static function () use (&$times): void {
            $times[] = hrtime(true);
        });
        $client = new TransportMcpClient($transport, new McpClientConfig(inputRequiredMaxRounds: 2));
        try {
            $client->callTool('lookup', []);
            self::fail('Expected bounded retries.');
        } catch (McpInputRequiredRoundsExceededException) {
            self::assertCount(3, $times);
            self::assertGreaterThanOrEqual(50_000_000, $times[1] - $times[0]);
            self::assertGreaterThanOrEqual(50_000_000, $times[2] - $times[1]);
            self::assertSame('waiting', $transport->requests[2]['params']['requestState']);
            self::assertArrayNotHasKey('inputResponses', $transport->requests[2]['params']);
        }
    }

    public function testClientMetaIsFallbackAndExplicitEmptyMetaOverridesIt(): void
    {
        $transport = new RecordingMcpTransport(['tools/call' => ['content' => []]]);
        $client = new TransportMcpClient($transport, new McpClientConfig(meta: ['client' => 'default', 'shared' => 1]));
        $client->callTool('lookup', ['argument' => true]);
        $client->callTool('lookup', [], ['call' => true]);
        $client->callTool('lookup', [], []);

        self::assertSame(['client' => 'default', 'shared' => 1], $transport->requests[0]['params']['_meta']);
        self::assertSame(['call' => true], $transport->requests[1]['params']['_meta']);
        self::assertSame([], $transport->requests[2]['params']['_meta']);
        self::assertSame(['argument' => true], $transport->requests[0]['params']['arguments']);
    }

    public function testClientMetaSurvivesInputRequiredRoundsAndLegacyTaskCalls(): void
    {
        $transport = new RecordingMcpTransport(['tools/call' => [
            ['requestState' => 'waiting'], ['content' => []],
        ]]);
        $client = new TransportMcpClient($transport, new McpClientConfig(meta: ['tenant' => 'test']));
        $client->callTool('lookup', []);
        self::assertSame(['tenant' => 'test'], $transport->requests[0]['params']['_meta']);
        self::assertSame(['tenant' => 'test'], $transport->requests[1]['params']['_meta']);

        $transport = new RecordingMcpTransport([
            'initialize' => ['capabilities' => ['tasks' => ['requests' => ['tools' => ['call' => true]]]]],
            'tools/list' => ['tools' => [['name' => 'slow', 'execution' => ['taskSupport' => 'optional']]]],
            'tools/call_as_task' => ['taskId' => 'task-1'],
            'tasks/get' => ['task' => ['status' => 'completed']],
            'tasks/get_result' => ['result' => ['content' => []]],
        ]);
        $client = new TransportMcpClient($transport, new McpClientConfig(
            useServerDiscovery: false,
            meta: ['tenant' => 'test'],
            taskExecution: new \Strands\Mcp\McpTaskExecutionConfig(),
        ));
        $client->initialize();
        $client->listTools();
        $client->callTool('slow', []);
        self::assertSame('tools/call_as_task', $transport->requests[2]['method']);
        self::assertSame(['tenant' => 'test'], $transport->requests[2]['params']['_meta']);
        $client->callToolAsTask('slow', []);
        self::assertSame(['tenant' => 'test'], $transport->requests[5]['params']['_meta']);
        $client->callToolAsTask('slow', [], []);
        self::assertSame([], $transport->requests[8]['params']['_meta']);
    }

    public function testProgressCallbackFailureIsLoggedWithoutFailingToolCall(): void
    {
        $transport = new NotifyingMcpTransport(['tools/call' => ['content' => []]]);
        $handler = new class implements McpProgressHandler {
            public int $calls = 0;

            public function handle(McpProgress $progress): void
            {
                $this->calls++;
                throw new \RuntimeException('user callback failed');
            }
        };
        $transport->withOnRequest(static function (string $method, array $params) use ($transport): void {
            $transport->queueNotification('notifications/progress', [
                'progressToken' => $params['_meta']['progressToken'], 'progress' => 1,
            ]);
        });
        $log = tempnam(sys_get_temp_dir(), 'mcp-progress-');
        self::assertNotFalse($log);
        $previous = ini_set('error_log', $log);
        try {
            $client = new TransportMcpClient($transport, new McpClientConfig(progressHandler: $handler));
            self::assertFalse($client->callTool('lookup', [])->isError);
            self::assertSame(1, $handler->calls);
            $warning = file_get_contents($log);
            self::assertNotFalse($warning);
            self::assertStringContainsString('progress callback failed', $warning);
            self::assertStringContainsString('user callback failed', $warning);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            unlink($log);
        }
    }

    public function testAdapterExposesClientAndForwardsLiveAgentCancellation(): void
    {
        $signal = new class implements CancellationSignal {
            public bool $cancelled = false;

            public function isCancelled(): bool
            {
                return $this->cancelled;
            }
        };
        $transport = new NotifyingMcpTransport(['tools/call' => ['content' => []]]);
        $client = new TransportMcpClient($transport, new McpClientConfig(meta: ['from' => 'agent']));
        $tool = McpToolAdapter::fromRemoteTool($client, new McpTool('lookup', 'Lookup', ['type' => 'object']));
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('unused')])));
        $context = new ToolContext(new ToolUseBlock('use-1', 'lookup', []), $agent, new StateStore(), $signal);
        self::assertSame($client, $tool->client());
        $transport->withOnRequest(static function () use ($signal): void {
            $signal->cancelled = true;
        });
        $stream = $tool->stream($context);
        iterator_to_array($stream);
        self::assertSame('error', $stream->getReturn()->status);
        self::assertSame(['from' => 'agent'], $transport->requests[0]['params']['_meta']);
        self::assertSame('notifications/cancelled', $transport->notifications[0]['method']);

        $stream = $tool->stream($context);
        iterator_to_array($stream);
        self::assertSame('error', $stream->getReturn()->status);
        self::assertCount(1, $transport->requests);
    }

    public function testConfigLoaderPreservesNewDefaultsAndAcceptsOverrides(): void
    {
        $defaults = new McpClientConfig(meta: ['tenant' => 'default'], listMaxPages: 3, useServerDiscovery: false);
        $servers = McpConfigLoader::resolve([
            'inherited' => ['url' => 'https://mcp.example.test'],
            'overridden' => [
                'url' => 'https://mcp.example.test', 'meta' => [], 'listMaxPages' => 5, 'useServerDiscovery' => true,
            ],
        ], defaults: $defaults);

        self::assertSame(['tenant' => 'default'], $servers['inherited']->clientConfig->meta);
        self::assertSame(3, $servers['inherited']->clientConfig->listMaxPages);
        self::assertFalse($servers['inherited']->clientConfig->useServerDiscovery);
        self::assertSame([], $servers['overridden']->clientConfig->meta);
        self::assertSame(5, $servers['overridden']->clientConfig->listMaxPages);
        self::assertTrue($servers['overridden']->clientConfig->useServerDiscovery);
    }
}
