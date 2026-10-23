<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Mcp\McpCancellationToken;
use Strands\Mcp\McpCancelTaskResult;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpCreateTaskResult;
use Strands\Mcp\McpElicitationHandler;
use Strands\Mcp\McpElicitationRequest;
use Strands\Mcp\McpElicitationResult;
use Strands\Mcp\McpGetTaskResult;
use Strands\Mcp\McpInputRequiredRoundsExceededException;
use Strands\Mcp\McpProtocolException;
use Strands\Mcp\McpTaskExecutionConfig;
use Strands\Mcp\McpTaskInputHandler;
use Strands\Mcp\McpTaskInputRequest;
use Strands\Mcp\McpTaskInputResponse;
use Strands\Mcp\McpTaskRequestOptions;
use Strands\Mcp\McpTaskRuntime;
use Strands\Mcp\McpTaskStatus;
use Strands\Mcp\McpToolResult;
use Strands\Mcp\McpUpdateTaskResult;
use Strands\Mcp\TransportMcpClient;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\TelemetryContext;
use Strands\Tests\Fixtures\NotifyingMcpTransport;
use Strands\Tests\Fixtures\RecordingMcpTransport;

final class CurrentMcpTasksV2Test extends TestCase
{
    /** @return array<string, mixed> */
    private static function task(string $status = 'working', string $type = 'task'): array
    {
        return [
            'resultType' => $type, 'taskId' => 'task-1', 'status' => $status,
            'createdAt' => '2026-09-01T00:00:00Z', 'lastUpdatedAt' => '2026-09-01T00:00:01Z',
            'ttlMs' => null, 'pollIntervalMs' => 0,
        ];
    }

    /** @return array<string, mixed> */
    private static function completed(string $text = 'done'): array
    {
        return self::task('completed', 'complete') + ['result' => ['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => $text]]]];
    }

    /** @return array<string, mixed> */
    private static function discovery(): array
    {
        return ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['extensions' => [TransportMcpClient::TASKS_EXTENSION => []]]];
    }

    /** @return array<string, mixed> */
    private static function input(): array
    {
        return ['method' => 'elicitation/create', 'params' => ['mode' => 'form', 'message' => 'Approve?', 'requestedSchema' => ['type' => 'object']]];
    }

    /**
     * @param array<string, array<string, mixed>|list<array<string, mixed>>> $responses
     * @return array{TransportMcpClient, RecordingMcpTransport, \stdClass}
     */
    private function client(array $responses, ?McpClientConfig $config = null): array
    {
        $transport = new RecordingMcpTransport(['server/discover' => self::discovery()] + $responses);
        $clock = (object) ['time' => 0.0, 'sleeps' => [], 'onSleep' => null];
        return [new TransportMcpClient($transport, $config ?? new McpClientConfig(taskExecution: new McpTaskExecutionConfig()), self::runtime($clock)), $transport, $clock];
    }

    public function testSubmitReturnsTypedHandleWithoutPollingAndDirectResultWithoutDiscriminator(): void
    {
        [$client, $transport] = $this->client(['tools/call' => [self::task(), ['resultType' => 'complete', 'content' => [], 'structuredContent' => 'scalar']]]);
        $handle = $client->submitTool('slow', ['value' => 42]);
        self::assertInstanceOf(McpCreateTaskResult::class, $handle);
        self::assertSame(McpTaskStatus::Working, $handle->status);
        self::assertSame(self::task(), $handle->toArray());
        self::assertSame('2026-07-28', $client->initializeResult()?->protocolVersion);
        self::assertSame(['server/discover', 'tools/call'], array_column($transport->requests, 'method'));
        self::assertSame(['value' => 42], $transport->requests[1]['params']['arguments']);
        self::assertArrayNotHasKey('task', $transport->requests[1]['params']);
        $result = $client->submitTool('direct');
        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertSame('scalar', $result->structuredContent);
        self::assertArrayNotHasKey('resultType', $result->toArray());
    }

    public function testPublicLifecycleAndPartialTypedInputUpdates(): void
    {
        [$client, $transport] = $this->client([
            'tasks/get' => self::completed(),
            'tasks/update' => ['resultType' => 'complete'],
            'tasks/cancel' => ['resultType' => 'complete'],
        ]);
        self::assertSame(McpTaskStatus::Completed, $client->getTask('task-1')->status);
        self::assertSame(['resultType' => 'complete'], $client->updateTask('task-1', ['approval' => new McpTaskInputResponse(['action' => 'decline'])])->toArray());
        self::assertInstanceOf(McpCancelTaskResult::class, $client->cancelTask('task-1'));
        self::assertSame(['approval' => ['action' => 'decline']], (array) $transport->requests[2]['params']['inputResponses']);
        self::assertSame('task-1', $transport->requests[3]['params']['taskId']);
    }

    public function testAutomaticCompletionDoesNotDependOnLegacyToolExecutionAnnotations(): void
    {
        [$client, $transport, $clock] = $this->client(['tools/call' => self::task(), 'tasks/get' => self::completed()]);
        self::assertSame('done', $client->callTool('slow', [])->content[0]->toArray()['text']);
        self::assertSame(['server/discover', 'tools/call', 'tasks/get'], array_column($transport->requests, 'method'));
        self::assertSame([10], $clock->sleeps);
    }

    public function testDefaultAndServerSuggestedPollingCadence(): void
    {
        $created = self::task();
        unset($created['pollIntervalMs']);
        $state = array_replace(self::task('working', 'complete'), ['pollIntervalMs' => 20]);
        [$client, , $clock] = $this->client(['tools/call' => $created, 'tasks/get' => [$state, self::completed()]]);
        $client->callTool('slow', []);
        self::assertEqualsWithDelta(1.02, $clock->time, 0.002);
        self::assertGreaterThanOrEqual(20, array_last($clock->sleeps));
        self::assertLessThanOrEqual(21, array_last($clock->sleeps));
    }

    public function testTaskInputIsAnsweredOncePerKeyAndStaleTerminalStateIsIgnored(): void
    {
        $handler = new class implements McpElicitationHandler {
            public int $calls = 0;

            public function handle(McpElicitationRequest $request): McpElicitationResult
            {
                $this->calls++;
                return McpElicitationResult::accept(['approved' => true]);
            }
        };
        $input = self::task('input_required', 'complete') + ['inputRequests' => ['approval' => self::input()]];
        $input['lastUpdatedAt'] = '2026-09-01T00:00:10Z';
        $stale = self::completed('stale');
        $done = self::completed('fresh');
        $done['lastUpdatedAt'] = '2026-09-01T00:00:11Z';
        [$client, $transport] = $this->client([
            'tools/call' => self::task('input_required'),
            'tasks/get' => [$input, $input, $stale, $done],
            'tasks/update' => ['resultType' => 'complete'],
        ], new McpClientConfig(taskExecution: new McpTaskExecutionConfig(), elicitationHandler: $handler));
        self::assertSame('fresh', $client->callTool('slow', [])->content[0]->toArray()['text']);
        self::assertSame(1, $handler->calls);
        self::assertCount(1, array_filter($transport->requests, static fn (array $request): bool => $request['method'] === 'tasks/update'));
    }

    public function testCoreInputRequiredRoundsAreFreshToolCallsBeforeTheHandle(): void
    {
        $handler = new class implements McpTaskInputHandler {
            public int $calls = 0;

            public function handle(McpTaskInputRequest $request, string $key): McpTaskInputResponse
            {
                $this->calls++;
                return new McpTaskInputResponse(['action' => 'accept']);
            }
        };
        [$client, $transport] = $this->client(['tools/call' => [
            ['inputRequests' => ['approval' => self::input()], 'requestState' => 'opaque'], self::task(),
        ]], new McpClientConfig(taskExecution: new McpTaskExecutionConfig(), taskInputHandler: $handler));
        self::assertInstanceOf(McpCreateTaskResult::class, $client->submitTool('slow', ['value' => 1]));
        self::assertSame(1, $handler->calls);
        self::assertSame('opaque', $transport->requests[2]['params']['requestState']);
        self::assertSame(['approval' => ['action' => 'accept']], (array) $transport->requests[2]['params']['inputResponses']);
        self::assertSame(['value' => 1], $transport->requests[2]['params']['arguments']);
    }

    public function testStateOnlySubmitPollingIsDelayedAndBounded(): void
    {
        [$client, $transport, $clock] = $this->client(['tools/call' => ['requestState' => 'waiting']], new McpClientConfig(
            taskExecution: new McpTaskExecutionConfig(),
            inputRequiredMaxRounds: 2,
        ));
        try {
            $client->submitTool('slow');
            self::fail('Expected retry bound.');
        } catch (McpInputRequiredRoundsExceededException) {
            self::assertCount(4, $transport->requests);
            self::assertSame([50, 50], $clock->sleeps);
        }
    }

    public function testEquivalentCreatedAtInstantsAndStaleFirstRead(): void
    {
        $created = array_replace(self::task(), ['lastUpdatedAt' => '2026-09-01T00:00:10Z']);
        $stale = self::completed('stale');
        $done = array_replace(self::completed(), ['createdAt' => '2026-09-01T02:00:00.000000+02:00', 'lastUpdatedAt' => '2026-09-01T00:00:11.0+00:00']);
        [$client, $transport] = $this->client(['tools/call' => $created, 'tasks/get' => [$stale, $done]]);
        self::assertSame('done', $client->callTool('slow', [])->content[0]->toArray()['text']);
        self::assertSame(['server/discover', 'tools/call', 'tasks/get', 'tasks/get'], array_column($transport->requests, 'method'));
    }

    public function testChangedCreationInstantCancelsRemoteTaskWithoutHidingError(): void
    {
        $done = array_replace(self::completed(), ['createdAt' => '2026-08-31T23:59:59Z']);
        [$client, $transport] = $this->client(['tools/call' => self::task(), 'tasks/get' => $done, 'tasks/cancel' => []]);
        try {
            $client->callTool('slow', []);
            self::fail('Expected invariant failure.');
        } catch (\UnexpectedValueException $exception) {
            self::assertStringContainsString('changed createdAt', $exception->getMessage());
            self::assertSame('tasks/cancel', array_last($transport->requests)['method'] ?? null);
        }
    }

    public function testTerminalFailuresAndCancellationMapToToolErrorsWithoutCleanup(): void
    {
        foreach (
            [
            self::task('failed', 'complete') + ['error' => ['code' => -32000, 'message' => 'boom', 'data' => ['retry' => false]], 'statusMessage' => 'details'],
            self::task('cancelled', 'complete') + ['statusMessage' => 'operator stopped it'],
            ] as $state
        ) {
            [$client, $transport] = $this->client(['tools/call' => self::task(), 'tasks/get' => $state]);
            $result = $client->callTool('slow', []);
            self::assertTrue($result->isError);
            self::assertSame($state['status'] === 'failed' ? 'boom: details' : 'operator stopped it', $result->content[0]->toArray()['text']);
            self::assertCount(3, $transport->requests);
        }
    }

    public function testTimeoutCleansUpAndPollingNeverExceedsDeadline(): void
    {
        [$client, $transport, $clock] = $this->client([
            'tools/call' => self::task(), 'tasks/get' => self::task('working', 'complete'), 'tasks/cancel' => ['resultType' => 'complete'],
        ], new McpClientConfig(taskExecution: new McpTaskExecutionConfig(pollTimeoutSeconds: 1, pollIntervalMilliseconds: 1)));
        $result = $client->callTool('slow', []);
        self::assertTrue($result->isError);
        self::assertStringContainsString('timed out after 1 seconds', $result->content[0]->toArray()['text']);
        self::assertEqualsWithDelta(1.0, $clock->time, 0.001);
        self::assertSame('tasks/cancel', array_last($transport->requests)['method'] ?? null);
    }

    public function testCancellationDuringCreateKeepsHandleForCleanupAndDirectResultNeedsNone(): void
    {
        foreach ([self::task(), ['resultType' => 'complete', 'content' => []]] as $response) {
            $token = new McpCancellationToken();
            $transport = new NotifyingMcpTransport([
                'server/discover' => self::discovery(), 'tools/call' => $response, 'tasks/cancel' => ['resultType' => 'complete'],
            ]);
            $transport->withOnRequest(static function (string $method) use ($token): void {
                if ($method === 'tools/call') {
                    $token->cancel();
                }
            });
            $client = new TransportMcpClient($transport, new McpClientConfig(taskExecution: new McpTaskExecutionConfig()), self::runtime((object) ['time' => 0.0, 'sleeps' => [], 'onSleep' => null]));
            self::assertTrue($client->callTool('slow', [], cancellation: $token)->isError);
            self::assertSame(
                ($response['resultType'] === 'task') ? ['server/discover', 'tools/call', 'tasks/cancel'] : ['server/discover', 'tools/call'],
                array_column($transport->requests, 'method'),
            );
        }
    }

    public function testCancellationBetweenPollsAndFailedInputHandlerCancelRemoteWork(): void
    {
        $token = new McpCancellationToken();
        $clock = (object) ['time' => 0.0, 'sleeps' => [], 'onSleep' => null];
        $clock->onSleep = static function () use ($token): void {
            $token->cancel();
        };
        $transport = new RecordingMcpTransport(['server/discover' => self::discovery(), 'tools/call' => self::task(), 'tasks/cancel' => ['resultType' => 'complete']]);
        $client = new TransportMcpClient($transport, new McpClientConfig(taskExecution: new McpTaskExecutionConfig()), self::runtime($clock));
        self::assertTrue($client->callTool('slow', [], cancellation: $token)->isError);
        self::assertSame(['server/discover', 'tools/call', 'tasks/cancel'], array_column($transport->requests, 'method'));

        [$client, $transport] = $this->client([
            'tools/call' => self::task(),
            'tasks/get' => self::task('input_required', 'complete') + ['inputRequests' => ['approval' => self::input()]],
            'tasks/cancel' => ['resultType' => 'complete'],
        ]);
        try {
            $client->callTool('slow', []);
            self::fail('Expected missing input handler error.');
        } catch (McpProtocolException $exception) {
            self::assertStringContainsString('No MCP input handler', $exception->getMessage());
            self::assertSame('tasks/cancel', array_last($transport->requests)['method'] ?? null);
        }
    }

    public function testLifecycleIsValidatedBeforeSubmissionAndTaskIdsMustMatch(): void
    {
        $transport = new RecordingMcpTransport(['server/discover' => ['supportedVersions' => ['2026-07-28'], 'capabilities' => []]]);
        $client = new TransportMcpClient($transport, new McpClientConfig(taskExecution: new McpTaskExecutionConfig()));
        try {
            $client->submitTool('slow');
            self::fail('Expected extension guard.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString(TransportMcpClient::TASKS_EXTENSION, $exception->getMessage());
            self::assertCount(1, $transport->requests);
        }
        [$client] = $this->client(['tasks/get' => array_replace(self::completed(), ['taskId' => 'other'])]);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('different taskId');
        $client->getTask('task-1');
    }

    public function testUnnegotiatedTaskHandleIsNotSilentlyConvertedToAnEmptyToolResult(): void
    {
        $transport = new RecordingMcpTransport(['tools/call' => self::task()]);
        $client = new TransportMcpClient($transport);
        $this->expectException(McpProtocolException::class);
        $this->expectExceptionMessage('without a negotiated');
        $client->callTool('slow', []);
    }

    public function testTasksMustBeEnabledBeforeAnyLifecycleNetworkRequest(): void
    {
        $transport = new RecordingMcpTransport([]);
        $client = new TransportMcpClient($transport);
        try {
            $client->getTask('task-1');
            self::fail('Expected configuration guard.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('taskExecution', $exception->getMessage());
            self::assertSame([], $transport->requests);
        }
    }

    public function testActiveTraceAndBaggageWinOverChosenMetaOnV2ToolCallsOnly(): void
    {
        [$client, $transport] = $this->client(['tools/call' => self::task(), 'tasks/get' => self::completed()], new McpClientConfig(
            taskExecution: new McpTaskExecutionConfig(),
            meta: ['default-only' => true, 'traceparent' => 'stale'],
        ));
        $context = TelemetryContext::create(baggage: ['tenant' => 'active tenant']);
        CurrentContext::run($context, static function () use ($client): void {
            $client->callTool('slow', [], ['per-call' => true, 'TraceParent' => 'override', 'baggage' => 'stale']);
        });
        $meta = $transport->requests[1]['params']['_meta'];
        self::assertSame($context->traceParent(), $meta['traceparent']);
        self::assertSame($context->baggageHeader(), $meta['baggage']);
        self::assertTrue($meta['per-call']);
        self::assertArrayNotHasKey('default-only', $meta);
        self::assertArrayNotHasKey('TraceParent', $meta);
        self::assertArrayNotHasKey('traceparent', $transport->requests[2]['params']['_meta']);
    }

    public function testTraceIsCapturedOnceAcrossCoreInputRequiredRetries(): void
    {
        $scope = null;
        $context = TelemetryContext::create(baggage: ['tenant' => 'original']);
        $transport = new NotifyingMcpTransport([
            'tools/call' => [['requestState' => 'poll'], ['content' => []]],
        ]);
        $transport->withOnRequest(static function () use (&$scope): void {
            if ($scope === null) {
                $scope = CurrentContext::activate(TelemetryContext::create(baggage: ['tenant' => 'changed']));
            }
        });
        $client = new TransportMcpClient($transport);
        CurrentContext::run($context, static function () use ($client, &$scope): void {
            try {
                $client->callTool('direct', []);
            } finally {
                $scope?->detach();
            }
        });
        self::assertSame($context->traceParent(), $transport->requests[0]['params']['_meta']['traceparent']);
        self::assertSame($transport->requests[0]['params']['_meta'], $transport->requests[1]['params']['_meta']);
    }

    public function testLegacyTaskCallsAlsoUseActiveContextWithoutChangingLegacyWireShape(): void
    {
        $transport = new RecordingMcpTransport([
            'tools/call_as_task' => ['taskId' => 'legacy'],
            'tasks/get' => ['task' => ['status' => 'completed']],
            'tasks/get_result' => ['result' => ['content' => []]],
        ]);
        $client = new TransportMcpClient($transport, new McpClientConfig(taskExecution: new McpTaskExecutionConfig(), meta: ['default' => true]));
        $context = TelemetryContext::create();
        CurrentContext::run($context, static fn () => $client->callToolAsTask('slow', [], ['override' => true]));
        self::assertSame(['override' => true, 'traceparent' => $context->traceParent()], $transport->requests[0]['params']['_meta']);
        self::assertSame('tools/call_as_task', $transport->requests[0]['method']);
    }

    /** @return iterable<string, array{class-string, array<string, mixed>}> */
    public static function malformedTasks(): iterable
    {
        foreach (
            [
            ['taskId' => ''], ['status' => 'unknown'], ['ttlMs' => -1], ['ttlMs' => 1.0], ['ttlMs' => true],
            ['pollIntervalMs' => -1], ['pollIntervalMs' => '10'], ['statusMessage' => 1],
            ['createdAt' => '2026-09-01T00:00:00'], ['createdAt' => 'invalid'],
            ['createdAt' => '2026-02-30T00:00:00Z'], ['lastUpdatedAt' => '2025-01-01T00:00:00Z'],
            ['createdAt' => '2026-09-01T00:00:00+25:00'], ['_meta' => 'invalid'],
            ['resultType' => null],
            ] as $index => $override
        ) {
            yield 'create-' . $index => [McpCreateTaskResult::class, array_replace(self::task(), $override)];
        }
        $missing = self::task();
        unset($missing['ttlMs']);
        yield 'missing-ttl' => [McpCreateTaskResult::class, $missing];
        foreach (['working', 'input_required', 'completed', 'failed', 'cancelled'] as $status) {
            foreach (['inputRequests', 'result', 'error'] as $key) {
                $allowed = ['input_required' => 'inputRequests', 'completed' => 'result', 'failed' => 'error'][$status] ?? null;
                if ($allowed !== $key) {
                    yield $status . '-' . $key => [McpGetTaskResult::class, self::task($status, 'complete') + [$key => null]];
                }
            }
        }
        yield 'missing-result' => [McpGetTaskResult::class, self::task('completed', 'complete')];
        yield 'bad-result-content' => [McpGetTaskResult::class, self::task('completed', 'complete') + ['result' => ['content' => [['type' => 'text', 'text' => 42]]]]];
        yield 'bad-error-code' => [McpGetTaskResult::class, self::task('failed', 'complete') + ['error' => ['code' => '1', 'message' => 'bad']]];
        yield 'bad-input-request' => [McpGetTaskResult::class, self::task('input_required', 'complete') + ['inputRequests' => ['id' => ['method' => 'invalid']]]];
        foreach (['taskId', 'status', 'statusMessage', 'createdAt', 'lastUpdatedAt', 'ttlMs', 'pollIntervalMs', 'inputRequests', 'result', 'error'] as $field) {
            yield 'bad-ack-' . $field => [McpUpdateTaskResult::class, ['resultType' => 'complete', $field => null]];
        }
        yield 'bad-ack-meta' => [McpCancelTaskResult::class, ['resultType' => 'complete', '_meta' => 'invalid']];
        yield 'bad-result-discriminator' => [McpGetTaskResult::class, self::task('completed', 'complete') + ['result' => ['content' => [], 'resultType' => null]]];
        yield 'bad-result-error-flag' => [McpGetTaskResult::class, self::task('completed', 'complete') + ['result' => ['content' => [], 'isError' => null]]];
        yield 'missing-ack-discriminator' => [McpCancelTaskResult::class, []];
    }

    /** @param class-string $class
     * @param array<string, mixed> $value
     */
    #[DataProvider('malformedTasks')]
    public function testMalformedTaskPayloadsAreRejected(string $class, array $value): void
    {
        $this->expectException(\UnexpectedValueException::class);
        new $class($value);
    }

    public function testPreCancelledSubmitDoesNotNegotiateOrSendRequests(): void
    {
        $transport = new RecordingMcpTransport([]);
        $client = new TransportMcpClient($transport, new McpClientConfig(taskExecution: new McpTaskExecutionConfig()));
        $token = new McpCancellationToken();
        $token->cancel();
        try {
            $client->submitTool('slow', options: new McpTaskRequestOptions(cancellation: $token));
            self::fail('Expected cancellation.');
        } catch (\Strands\Mcp\McpTaskCancelledException) {
            self::assertSame([], $transport->requests);
        }
    }

    public function testTaskInputsSupportRootsAndSamplingAndValidateResponses(): void
    {
        self::assertSame('roots/list', (new McpTaskInputRequest(['method' => 'roots/list']))->method);
        $response = new McpTaskInputResponse(['roots' => [['uri' => 'file:///workspace', 'name' => 'workspace']]]);
        self::assertCount(1, $response->value['roots']);
        $sampling = new McpTaskInputRequest(['method' => 'sampling/createMessage', 'params' => [
            'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Hello']]], 'maxTokens' => 10,
        ]]);
        self::assertSame('sampling/createMessage', $sampling->method);
        self::assertSame('assistant', (new McpTaskInputResponse([
            'role' => 'assistant', 'model' => 'fake', 'content' => ['type' => 'text', 'text' => 'Hi'],
        ]))->value['role']);
        $this->expectException(\UnexpectedValueException::class);
        new McpTaskInputResponse(['action' => 'accept', 'content' => 'invalid']);
    }

    private static function runtime(\stdClass $state): McpTaskRuntime
    {
        return new class ($state) implements McpTaskRuntime {
            public function __construct(private \stdClass $state)
            {
            }

            public function now(): float
            {
                return $this->state->time;
            }

            public function sleep(int $milliseconds): void
            {
                $this->state->sleeps[] = $milliseconds;
                $this->state->time += $milliseconds / 1_000;
                if ($this->state->onSleep !== null) {
                    ($this->state->onSleep)();
                }
            }
        };
    }
}
