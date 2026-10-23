<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Mcp\HttpMcpTransport;
use Strands\Mcp\McpCancellationToken;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpConfigLoader;
use Strands\Mcp\McpConnectionException;
use Strands\Mcp\McpElicitationHandler;
use Strands\Mcp\McpElicitationRequest;
use Strands\Mcp\McpElicitationResult;
use Strands\Mcp\McpTaskTimeoutException;
use Strands\Mcp\McpProtocolException;
use Strands\Mcp\McpRequestOptions;
use Strands\Mcp\McpRequestOptionsTransport;
use Strands\Mcp\McpTaskExecutionConfig;
use Strands\Mcp\McpTaskHeaders;
use Strands\Mcp\McpTaskInputResponse;
use Strands\Mcp\McpTaskRequestOptions;
use Strands\Mcp\McpTaskRuntime;
use Strands\Mcp\StdioMcpTransport;
use Strands\Mcp\TransportMcpClient;
use Strands\Support\Json;
use Strands\Tests\Fixtures\RecordingMcpTransport;

final class CurrentMcpTaskTransportTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function discovery(): array
    {
        return ['resultType' => 'complete', 'supportedVersions' => ['2026-07-28'], 'capabilities' => ['extensions' => [TransportMcpClient::TASKS_EXTENSION => []]]];
    }

    /** @return array<string, mixed> */
    private static function task(): array
    {
        return [
            'resultType' => 'task', 'taskId' => 'task/世界', 'status' => 'working',
            'createdAt' => '2026-09-01T00:00:00Z', 'lastUpdatedAt' => '2026-09-01T00:00:00Z',
            'ttlMs' => 60_000, 'pollIntervalMs' => 0,
        ];
    }

    public function testHttpTaskHeadersMetadataTimeoutsAndNoStickyRequestOptions(): void
    {
        $responses = [
            self::discovery(),
            ['tools' => [['name' => 'slow', 'inputSchema' => ['type' => 'object', 'properties' => [
                'tenant' => ['type' => 'string', 'x-mcp-header' => 'Tenant'],
            ]]]]],
            self::task(),
            array_replace(self::task(), ['resultType' => 'complete', 'status' => 'completed', 'result' => ['content' => []]]),
            ['resultType' => 'complete'], ['resultType' => 'complete'], ['ok' => true],
        ];
        $httpResponses = [];
        foreach ($responses as $id => $response) {
            $httpResponses[] = new Response(200, [], Json::encode(['jsonrpc' => '2.0', 'id' => $id + 1, 'result' => $response]));
        }
        $history = [];
        $stack = HandlerStack::create(new MockHandler($httpResponses));
        $stack->push(Middleware::history($history));
        $transport = new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => $stack]), [
            'Authorization' => 'Bearer static', 'mcp-name' => 'spoofed',
        ], timeoutSeconds: 30);
        $client = new TransportMcpClient($transport, new McpClientConfig(
            taskExecution: new McpTaskExecutionConfig(),
            meta: ['tenant-meta' => 'default', 'io.modelcontextprotocol/protocolVersion' => 'stale'],
            capabilities: ['extensions' => ['example.com/other' => ['enabled' => true]]],
        ));
        $client->initialize();
        $client->listTools();
        $client->submitTool('slow', ['tenant' => '世界'], options: new McpTaskRequestOptions(250));
        $client->getTask('task/世界', new McpTaskRequestOptions(120));
        $client->updateTask('task/世界', ['approval' => new McpTaskInputResponse(['action' => 'decline'])]);
        $client->cancelTask('task/世界');
        $transport->request('ping');

        self::assertIsArray($history);
        $tool = $history[2]['request'];
        self::assertSame('tools/call', $tool->getHeaderLine('Mcp-Method'));
        self::assertSame('slow', $tool->getHeaderLine('Mcp-Name'));
        self::assertSame('=?base64?' . base64_encode('世界') . '?=', $tool->getHeaderLine('Mcp-Param-Tenant'));
        self::assertSame('Bearer static', $tool->getHeaderLine('Authorization'));
        self::assertLessThanOrEqual(0.25, $history[2]['options']['timeout']);
        self::assertGreaterThan(0, $history[2]['options']['timeout']);
        $body = Json::decodeObject((string) $tool->getBody());
        self::assertSame(['tenant' => '世界'], $body['params']['arguments']);
        self::assertArrayNotHasKey('task', $body['params']);
        self::assertSame('default', $body['params']['_meta']['tenant-meta']);
        self::assertSame('2026-07-28', $body['params']['_meta']['io.modelcontextprotocol/protocolVersion']);
        self::assertSame('strands-php', $body['params']['_meta']['io.modelcontextprotocol/clientInfo']['name']);
        self::assertArrayHasKey(TransportMcpClient::TASKS_EXTENSION, $body['params']['_meta']['io.modelcontextprotocol/clientCapabilities']['extensions']);
        self::assertSame(['enabled' => true], $body['params']['_meta']['io.modelcontextprotocol/clientCapabilities']['extensions']['example.com/other']);
        foreach ([3 => 'tasks/get', 4 => 'tasks/update', 5 => 'tasks/cancel'] as $index => $method) {
            self::assertSame($method, $history[$index]['request']->getHeaderLine('Mcp-Method'));
            self::assertSame('=?base64?' . base64_encode('task/世界') . '?=', $history[$index]['request']->getHeaderLine('Mcp-Name'));
            self::assertFalse($history[$index]['request']->hasHeader('Mcp-Param-Tenant'));
        }
        self::assertSame(0.12, $history[3]['options']['timeout']);
        self::assertFalse($history[6]['request']->hasHeader('Mcp-Method'));
        self::assertSame('spoofed', $history[6]['request']->getHeaderLine('Mcp-Name'));
        self::assertSame(30, $history[6]['options']['timeout']);
    }

    public function testOptionsRestoreAfterProtocolErrorAndErrorDataSurvives(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], Json::encode(['error' => ['code' => -32001, 'message' => 'denied', 'data' => ['retry' => false]]])),
            new Response(200, [], Json::encode(['result' => ['ok' => true]])),
        ]));
        $stack->push(Middleware::history($history));
        $transport = new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => $stack]));
        try {
            $transport->requestWithOptions('tasks/get', ['taskId' => 'id'], new McpRequestOptions(10, ['Mcp-Name' => 'id']));
            self::fail('Expected protocol error.');
        } catch (McpProtocolException $exception) {
            self::assertSame(-32001, $exception->jsonRpcCode);
            self::assertSame(['retry' => false], $exception->data);
        }
        $transport->request('ping');
        self::assertIsArray($history);
        self::assertSame(30, $history[1]['options']['timeout']);
        self::assertFalse($history[1]['request']->hasHeader('Mcp-Name'));
    }

    public function testCancellationCleanupHasIndependentBoundAndIgnoresCleanupFailure(): void
    {
        $token = new McpCancellationToken();
        $transport = new class ($token, self::discovery(), self::task()) implements McpRequestOptionsTransport {
            /** @var list<array{string, McpRequestOptions}> */
            public array $requests = [];

            /** @param array<string, mixed> $discovery
             * @param array<string, mixed> $task
             */
            public function __construct(private McpCancellationToken $token, private array $discovery, private array $task)
            {
            }

            public function request(string $method, array $params = []): array
            {
                return $this->discovery;
            }

            public function requestWithOptions(string $method, array $params, McpRequestOptions $options): array
            {
                $this->requests[] = [$method, $options];
                if ($method === 'server/discover') {
                    return $this->discovery;
                }
                if ($method === 'tasks/cancel') {
                    throw new \RuntimeException('cleanup also failed');
                }
                $this->token->cancel();
                return $this->task;
            }
        };
        $client = new TransportMcpClient($transport, new McpClientConfig(taskExecution: new McpTaskExecutionConfig(requestTimeoutMilliseconds: 5_000)));
        self::assertTrue($client->callTool('slow', [], cancellation: $token)->isError);
        self::assertSame(['server/discover', 'tools/call', 'tasks/cancel'], array_column($transport->requests, 0));
        self::assertLessThanOrEqual(5_000, $transport->requests[0][1]->timeoutMilliseconds);
        self::assertLessThanOrEqual(5_000, $transport->requests[1][1]->timeoutMilliseconds);
        self::assertSame(1_000, $transport->requests[2][1]->timeoutMilliseconds);
    }

    public function testOverallBudgetClampsRequestsAndCleansUpAnOverdueCreateHandle(): void
    {
        $state = (object) ['time' => 0.0, 'requests' => []];
        $runtime = new class ($state) implements McpTaskRuntime {
            public function __construct(private \stdClass $state)
            {
            }

            public function now(): float
            {
                return $this->state->time;
            }

            public function sleep(int $milliseconds): void
            {
                $this->state->time += $milliseconds / 1_000;
            }
        };
        $transport = new class ($state, self::discovery(), self::task()) implements McpRequestOptionsTransport {
            /**
             * @param array<string, mixed> $discovery
             * @param array<string, mixed> $task
             */
            public function __construct(private \stdClass $state, private array $discovery, private array $task)
            {
            }

            public function request(string $method, array $params = []): array
            {
                return $this->discovery;
            }

            public function requestWithOptions(string $method, array $params, McpRequestOptions $options): array
            {
                $this->state->requests[] = [$method, $options];
                if ($method === 'server/discover') {
                    return $this->discovery;
                }
                if ($method === 'tasks/cancel') {
                    return ['resultType' => 'complete'];
                }
                // Model an optionless/custom runtime that returns after its budget.
                $this->state->time = 2.0;
                return $this->task;
            }
        };
        $client = new TransportMcpClient($transport, new McpClientConfig(taskExecution: new McpTaskExecutionConfig(
            pollTimeoutSeconds: 1,
            requestTimeoutMilliseconds: 5_000,
        )), $runtime);
        $result = $client->callTool('slow', []);
        self::assertTrue($result->isError);
        self::assertStringContainsString('timed out', $result->content[0]->toArray()['text']);
        self::assertSame(['server/discover', 'tools/call', 'tasks/cancel'], array_column($state->requests, 0));
        self::assertSame([1_000, 1_000, 1_000], array_map(static fn (array $entry): int => $entry[1]->timeoutMilliseconds, $state->requests));
    }

    public function testLegacyCapabilitiesCannotRouteFinalizedLifecycle(): void
    {
        $transport = new RecordingMcpTransport(['initialize' => [
            'protocolVersion' => '2025-11-25',
            'capabilities' => ['extensions' => [TransportMcpClient::TASKS_EXTENSION => []]],
        ]]);
        $client = new TransportMcpClient($transport, new McpClientConfig(useServerDiscovery: false, taskExecution: new McpTaskExecutionConfig()));
        try {
            $client->getTask('task-1');
            self::fail('Expected era guard.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('negotiated MCP protocol', $exception->getMessage());
            self::assertSame(['initialize'], array_column($transport->requests, 'method'));
        }
    }

    public function testStdioHonorsPerRequestTimeoutWithoutChangingTheBaseInterface(): void
    {
        $transport = new StdioMcpTransport(PHP_BINARY, ['-r', 'declare(strict_types=1); fgets(STDIN); usleep(2_000_000);'], timeoutSeconds: 30);
        try {
            $transport->requestWithOptions('tasks/get', ['taskId' => 'id'], new McpRequestOptions(20));
            self::fail('Expected bounded timeout.');
        } catch (McpConnectionException $exception) {
            self::assertStringContainsString('Timed out', $exception->getMessage());
        } finally {
            $transport->close();
        }
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function numericInputKeys(): iterable
    {
        yield 'zero' => [['0'], 'accept'];
        yield 'consecutive' => [['0', '1'], 'decline'];
        yield 'cancel' => [['0'], 'cancel'];
    }

    /** @param list<string> $keys */
    #[DataProvider('numericInputKeys')]
    public function testNumericInputMapsAndEmptyElicitationContentInActualHttpJson(array $keys, string $action): void
    {
        $handler = new class ($action) implements McpElicitationHandler {
            public function __construct(private string $action)
            {
            }

            public function handle(McpElicitationRequest $request): McpElicitationResult
            {
                return match ($this->action) {
                    'accept' => McpElicitationResult::accept(),
                    'decline' => McpElicitationResult::decline(),
                    default => McpElicitationResult::cancel(),
                };
            }
        };
        $inputs = [];
        $responses = [];
        foreach ($keys as $key) {
            $inputs[$key] = ['method' => 'elicitation/create', 'params' => [
                'mode' => 'form', 'message' => 'Approve?', 'requestedSchema' => ['type' => 'object'],
            ]];
            $responses[$key] = new McpTaskInputResponse(['action' => $action, 'content' => []]);
        }
        $wireResponses = [
            self::discovery(), ['inputRequests' => (object) $inputs, 'requestState' => 'opaque'],
            ['resultType' => 'complete', 'content' => []], ['resultType' => 'complete'],
        ];
        $history = [];
        $mock = [];
        foreach ($wireResponses as $index => $response) {
            $mock[] = new Response(200, [], Json::encode(['jsonrpc' => '2.0', 'id' => $index + 1, 'result' => $response]));
        }
        $stack = HandlerStack::create(new MockHandler($mock));
        $stack->push(Middleware::history($history));
        $client = new TransportMcpClient(new HttpMcpTransport('https://mcp.example.test', new Client(['handler' => $stack])), new McpClientConfig(
            taskExecution: new McpTaskExecutionConfig(),
            elicitationHandler: $handler,
        ));
        $client->submitTool('input');
        $client->updateTask('task-id', $responses);
        self::assertIsArray($history);
        foreach ([2, 3] as $index) {
            // Decode without associative arrays: [] and {} must remain distinct.
            $body = json_decode((string) $history[$index]['request']->getBody(), flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(\stdClass::class, $body->params->inputResponses);
            foreach ($keys as $key) {
                $answer = $body->params->inputResponses->{$key};
                self::assertSame($action, $answer->action);
                self::assertFalse(property_exists($answer, 'content'));
            }
        }
        foreach ([McpElicitationResult::accept(), McpElicitationResult::decline(), McpElicitationResult::cancel()] as $result) {
            $json = json_decode(Json::encode($result), flags: JSON_THROW_ON_ERROR);
            self::assertFalse(property_exists($json, 'content'));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function firstUseOperations(): iterable
    {
        foreach (['submit', 'get', 'update', 'cancel', 'automatic'] as $operation) {
            yield $operation => [$operation];
        }
    }

    #[DataProvider('firstUseOperations')]
    public function testFirstUseNegotiationConsumesTheTaskBudgetAndPreventsLaterDispatch(string $operation): void
    {
        $state = (object) ['time' => 0.0, 'requests' => []];
        $runtime = new class ($state) implements McpTaskRuntime {
            public function __construct(private \stdClass $state)
            {
            }

            public function now(): float
            {
                return $this->state->time;
            }

            public function sleep(int $milliseconds): void
            {
                $this->state->time += $milliseconds / 1_000;
            }
        };
        $transport = new class ($state, self::discovery()) implements McpRequestOptionsTransport {
            /** @param array<string, mixed> $discovery */
            public function __construct(private \stdClass $state, private array $discovery)
            {
            }

            public function request(string $method, array $params = []): array
            {
                throw new \LogicException('Negotiation must use bounded request options.');
            }

            public function requestWithOptions(string $method, array $params, McpRequestOptions $options): array
            {
                $this->state->requests[] = [$method, $options->timeoutMilliseconds];
                $this->state->time += 2.0;
                return $this->discovery;
            }
        };
        $client = new TransportMcpClient($transport, new McpClientConfig(taskExecution: new McpTaskExecutionConfig(pollTimeoutSeconds: 1)), $runtime);
        $options = new McpTaskRequestOptions(1);
        if ($operation === 'automatic') {
            $result = $client->callTool('slow', []);
            self::assertTrue($result->isError);
            self::assertSame([['server/discover', 1_000]], $state->requests);
            return;
        }
        try {
            match ($operation) {
                'submit' => $client->submitTool('slow', options: $options),
                'get' => $client->getTask('task-id', $options),
                'update' => $client->updateTask('task-id', [], $options),
                default => $client->cancelTask('task-id', $options),
            };
            self::fail('Expected negotiation to exhaust the original deadline.');
        } catch (McpTaskTimeoutException) {
            self::assertSame([['server/discover', 1]], $state->requests);
        }
    }

    public function testAutomaticPollingRetainsTheBudgetRemainingAfterNegotiation(): void
    {
        $state = (object) ['time' => 0.0, 'requests' => []];
        $runtime = new class ($state) implements McpTaskRuntime {
            public function __construct(private \stdClass $state)
            {
            }

            public function now(): float
            {
                return $this->state->time;
            }

            public function sleep(int $milliseconds): void
            {
                $this->state->time += $milliseconds / 1_000;
            }
        };
        $transport = new class ($state, self::discovery(), self::task()) implements McpRequestOptionsTransport {
            /**
             * @param array<string, mixed> $discovery
             * @param array<string, mixed> $task
             */
            public function __construct(private \stdClass $state, private array $discovery, private array $task)
            {
            }

            public function request(string $method, array $params = []): array
            {
                throw new \LogicException('Task traffic must carry a request budget.');
            }

            public function requestWithOptions(string $method, array $params, McpRequestOptions $options): array
            {
                $this->state->requests[] = [$method, $options->timeoutMilliseconds];
                if ($method === 'server/discover') {
                    $this->state->time += 0.75;
                    return $this->discovery;
                }
                if ($method === 'tasks/cancel') {
                    return ['resultType' => 'complete'];
                }
                return array_replace($this->task, ['pollIntervalMs' => 10_000]);
            }
        };
        $client = new TransportMcpClient($transport, new McpClientConfig(taskExecution: new McpTaskExecutionConfig(pollTimeoutSeconds: 1)), $runtime);
        self::assertTrue($client->callTool('slow', [])->isError);
        self::assertEqualsWithDelta(1.0, $state->time, 0.001);
        self::assertSame([
            ['server/discover', 1_000], ['tools/call', 250], ['tasks/cancel', 1_000],
        ], $state->requests);
    }

    public function testNdjsonStdioBuffersChunksAndRoutesNotificationsAndServerRequests(): void
    {
        $script = <<<'PHP'
        declare(strict_types=1);
        $line = fgets(STDIN);
        $call = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if ($call['method'] !== 'tools/call' || strlen($call['params']['large']) !== 100_000) {
            exit(1);
        }
        $messages = [
            ['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => ['progressToken' => 'token', 'progress' => 1]],
            ['jsonrpc' => '2.0', 'id' => $call['id'], 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'id' => 'server-request', 'method' => 'unknown/server-method'],
        ];
        foreach ($messages as $message) {
            fwrite(STDOUT, json_encode($message, JSON_THROW_ON_ERROR) . "\n");
        }
        fflush(STDOUT);
        $ping = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        $unknown = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        if ($ping['id'] !== $call['id'] || !array_key_exists('result', $ping) || $unknown['error']['code'] !== -32601) {
            exit(2);
        }
        $response = json_encode(['jsonrpc' => '2.0', 'id' => $call['id'], 'result' => [
            'content' => [['type' => 'text', 'text' => str_repeat('x', 100_000) . "\nlast line"]],
        ]], JSON_THROW_ON_ERROR) . "\n";
        fwrite(STDOUT, substr($response, 0, 7));
        fflush(STDOUT);
        usleep(2_000);
        fwrite(STDOUT, substr($response, 7));
        fflush(STDOUT);
        $cancel = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        if ($cancel['method'] !== 'tasks/cancel') {
            exit(3);
        }
        fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $cancel['id'], 'result' => ['resultType' => 'complete']], JSON_THROW_ON_ERROR) . "\n");
        fflush(STDOUT);
        PHP;
        $transport = new StdioMcpTransport(PHP_BINARY, ['-r', $script], timeoutSeconds: 2);
        try {
            $result = $transport->request('tools/call', ['large' => str_repeat('a', 100_000)]);
            self::assertSame(str_repeat('x', 100_000) . "\nlast line", $result['content'][0]['text']);
            self::assertSame([[
                'method' => 'notifications/progress', 'params' => ['progressToken' => 'token', 'progress' => 1],
            ]], $transport->drainNotifications());
            self::assertSame([], $transport->drainNotifications());
            self::assertSame(['resultType' => 'complete'], $transport->request('tasks/cancel', ['taskId' => 'task-1']));
        } finally {
            $transport->close();
        }
    }

    public function testRealLineServerTaskCancellationAndOverallTimeoutCleanup(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'mcp-line-task-');
        self::assertNotFalse($log);
        $script = <<<'PHP'
        declare(strict_types=1);
        while (($line = fgets(STDIN)) !== false) {
            $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            file_put_contents($argv[1], $line, FILE_APPEND);
            $result = match ($request['method']) {
                'server/discover' => ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['extensions' => ['io.modelcontextprotocol/tasks' => (object) []]]],
                'tools/call' => [
                    'resultType' => 'task', 'taskId' => 'line-task', 'status' => 'working',
                    'createdAt' => '2026-09-01T00:00:00Z', 'lastUpdatedAt' => '2026-09-01T00:00:00Z', 'ttlMs' => null, 'pollIntervalMs' => 0,
                ],
                'tasks/cancel' => ['resultType' => 'complete'],
                default => null,
            };
            if ($result === null) {
                // Stay responsive to tasks/cancel while tasks/get has no reply.
                continue;
            }
            fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result], JSON_THROW_ON_ERROR) . "\n");
            fflush(STDOUT);
        }
        PHP;
        $client = new TransportMcpClient(
            new StdioMcpTransport(PHP_BINARY, ['-r', $script, $log], timeoutSeconds: 5),
            new McpClientConfig(taskExecution: new McpTaskExecutionConfig(pollTimeoutSeconds: 1)),
        );
        try {
            $handle = $client->submitTool('explicit');
            self::assertInstanceOf(\Strands\Mcp\McpCreateTaskResult::class, $handle);
            self::assertSame(['resultType' => 'complete'], $client->cancelTask($handle->taskId)->toArray());
            $result = $client->callTool('stall', []);
            self::assertTrue($result->isError);
            self::assertStringContainsString('Task line-task timed out after 1 seconds', $result->content[0]->toArray()['text']);
            $lines = file($log, FILE_IGNORE_NEW_LINES);
            self::assertNotFalse($lines);
            $requests = array_map(static fn (string $line): array => Json::decodeObject($line), $lines);
            self::assertSame([
                'server/discover', 'tools/call', 'tasks/cancel', 'tools/call', 'tasks/get', 'tasks/cancel',
            ], array_column($requests, 'method'));
        } finally {
            $client->close();
            unlink($log);
        }
    }

    public function testEarlyLineServerConnectionDropIsNotReportedAsOverallTimeout(): void
    {
        $script = <<<'PHP'
        declare(strict_types=1);
        while (($line = fgets(STDIN)) !== false) {
            $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($request['method'] === 'tasks/get') {
                exit(0);
            }
            $result = match ($request['method']) {
                'tools/call' => [
                    'resultType' => 'task', 'taskId' => 'line-task', 'status' => 'working',
                    'createdAt' => '2026-09-01T00:00:00Z', 'lastUpdatedAt' => '2026-09-01T00:00:00Z', 'ttlMs' => null, 'pollIntervalMs' => 0,
                ],
                'tasks/cancel' => ['resultType' => 'complete'],
                default => ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['extensions' => ['io.modelcontextprotocol/tasks' => (object) []]]],
            };
            fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result], JSON_THROW_ON_ERROR) . "\n");
            fflush(STDOUT);
        }
        PHP;
        $client = new TransportMcpClient(new StdioMcpTransport(PHP_BINARY, ['-r', $script], timeoutSeconds: 2), new McpClientConfig(
            taskExecution: new McpTaskExecutionConfig(pollTimeoutSeconds: 5),
        ));
        try {
            $this->expectException(McpConnectionException::class);
            $this->expectExceptionMessage('Connection to the MCP server was closed.');
            $client->callTool('drop', []);
        } finally {
            $client->close();
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function headerValues(): iterable
    {
        foreach (['task-1', 'task/one', "a\tb", 'a b'] as $value) {
            yield $value => [$value, $value];
        }
        foreach (['', ' leading', 'trailing ', '世界', "a\nb", '=?base64?YWJj?='] as $index => $value) {
            yield 'encoded-' . $index => [$value, '=?base64?' . base64_encode($value) . '?='];
        }
    }

    #[DataProvider('headerValues')]
    public function testHeaderSentinelEncoding(string $value, string $expected): void
    {
        self::assertSame($expected, McpTaskHeaders::encode($value));
    }

    public function testParamHeadersFollowReachablePropertiesAndSkipAbsentOrUnsafeValues(): void
    {
        $schema = ['properties' => [
            'nested' => ['type' => 'object', 'properties' => ['tenant' => ['type' => 'string', 'x-mcp-header' => 'Tenant']]],
            'flag' => ['type' => 'boolean', 'x-mcp-header' => 'Flag'],
            'number' => ['type' => 'number', 'x-mcp-header' => 'Number'],
            'missing' => ['type' => 'string', 'x-mcp-header' => 'Missing'],
            'unsafe' => ['type' => 'integer', 'x-mcp-header' => 'Unsafe'],
            'nan' => ['type' => 'number', 'x-mcp-header' => 'Nan'],
        ]];
        self::assertSame(['Mcp-Param-Tenant' => 'tenant-1', 'Mcp-Param-Flag' => 'false', 'Mcp-Param-Number' => '1.5'], McpTaskHeaders::parameters($schema, [
            'nested' => ['tenant' => 'tenant-1'], 'flag' => false, 'number' => 1.5, 'unsafe' => PHP_INT_MAX, 'nan' => NAN,
        ]));
    }

    public function testParamNumberFormattingMatchesSafeJavascriptPrimitives(): void
    {
        $schema = ['properties' => [
            'small' => ['type' => 'number', 'x-mcp-header' => 'Small'],
            'exponent' => ['type' => 'number', 'x-mcp-header' => 'Exponent'],
            'precision' => ['type' => 'number', 'x-mcp-header' => 'Precision'],
            'zero' => ['type' => 'number', 'x-mcp-header' => 'Zero'],
        ]];
        self::assertSame([
            'Mcp-Param-Small' => '0.0000012', 'Mcp-Param-Exponent' => '1e-7',
            'Mcp-Param-Precision' => '1.2345678901234567', 'Mcp-Param-Zero' => '0',
        ], McpTaskHeaders::parameters($schema, ['small' => 1.2e-6, 'exponent' => 1e-7, 'precision' => 1.2345678901234567, 'zero' => -0.0]));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidHeaderSchemas(): iterable
    {
        yield 'root' => [['type' => 'string', 'x-mcp-header' => 'Root']];
        yield 'union-type' => [['properties' => ['value' => ['type' => ['string', 'null'], 'x-mcp-header' => 'Value']]]];
        yield 'object-type' => [['properties' => ['value' => ['type' => 'object', 'x-mcp-header' => 'Value']]]];
        yield 'bad-token' => [['properties' => ['value' => ['type' => 'string', 'x-mcp-header' => 'Bad Name']]]];
        yield 'duplicate' => [['properties' => [
            'first' => ['type' => 'string', 'x-mcp-header' => 'Tenant'],
            'second' => ['type' => 'string', 'x-mcp-header' => 'tenant'],
        ]]];
        foreach (['items', 'prefixItems', 'contains', 'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems', 'propertyNames', 'patternProperties', 'dependentSchemas', 'oneOf', 'anyOf', 'allOf', 'not', 'if', 'then', 'else', '$defs', 'definitions'] as $keyword) {
            $node = ['type' => 'string', 'x-mcp-header' => 'Unreachable'];
            $branch = in_array($keyword, ['prefixItems', 'oneOf', 'anyOf', 'allOf'], true) ? [$node] : $node;
            if (in_array($keyword, ['patternProperties', 'dependentSchemas', '$defs', 'definitions'], true)) {
                $branch = ['hidden' => $node];
            }
            yield $keyword => [[
                'properties' => ['value' => ['type' => 'string', 'x-mcp-header' => 'Valid']], $keyword => $branch,
            ]];
        }
    }

    /** @param array<string, mixed> $schema */
    #[DataProvider('invalidHeaderSchemas')]
    public function testAnyInvalidDeclarationDisablesAllParamHeaders(array $schema): void
    {
        self::assertSame([], McpTaskHeaders::parameters($schema, ['value' => 'present', 'first' => 'one', 'second' => 'two']));
    }

    public function testLoaderCarriesTaskRequestTimeoutAndDefaultPollingInterval(): void
    {
        $servers = McpConfigLoader::resolve(['mcp' => ['url' => 'https://mcp.example.test', 'tasksConfig' => ['requestTimeoutMilliseconds' => 123]]]);
        self::assertSame(123, $servers['mcp']->clientConfig->taskExecution?->requestTimeoutMilliseconds);
        self::assertSame(1_000, $servers['mcp']->clientConfig->taskExecution->pollIntervalMilliseconds);
    }
}
