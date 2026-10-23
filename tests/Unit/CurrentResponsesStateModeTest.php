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
use Psr\Http\Message\RequestInterface;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Exceptions\ConfigurationException;
use Strands\Exceptions\ModelException;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\BedrockMantleConfig;
use Strands\Models\CacheConfig;
use Strands\Models\OpenAIResponsesModel;
use Strands\Models\StreamOptions;
use Strands\Models\StructuredOutputRequest;
use Strands\Support\Json;
use Strands\Tools\ToolChoice;
use Strands\Tools\ToolSpec;

final class CurrentResponsesStateModeTest extends TestCase
{
    /** @return iterable<string, array{?bool, bool}> */
    public static function modes(): iterable
    {
        foreach ([null, false, true] as $stateful) {
            foreach ([false, true] as $streaming) {
                yield ($stateful === null ? 'default' : ($stateful ? 'stateful' : 'stateless')) . ($streaming ? ' SSE' : ' JSON')
                    => [$stateful, $streaming];
            }
        }
    }

    #[DataProvider('modes')]
    public function testModeControlsStorageChainingAndStateExtraction(?bool $stateful, bool $streaming): void
    {
        $requests = [];
        $model = $this->model($stateful, $streaming, $this->client($requests, [$this->success($streaming)]));
        $state = new StateStore(['response_id' => 'resp_previous', 'sentinel' => ['keep' => true]]);
        $stream = $model->streamAggregated([Message::user('Hello')], new StreamOptions(modelState: $state));
        iterator_to_array($stream, false);
        self::assertSame($stateful === true, $model->isStateful());
        self::assertSame('Done', $stream->getReturn()->message->text());
        $body = $this->body($requests[0]);
        self::assertSame($stateful === true, $body['store']);
        if ($stateful === true) {
            self::assertSame('resp_previous', $body['previous_response_id']);
            self::assertSame($streaming ? 'resp_created' : 'resp_direct', $state->get('response_id'));
        } else {
            self::assertArrayNotHasKey('previous_response_id', $body);
            self::assertSame('resp_previous', $state->get('response_id'));
        }
        self::assertSame(['keep' => true], $state->get('sentinel'));
    }

    #[DataProvider('modes')]
    public function testModesAlsoWorkWithoutAModelStateStore(?bool $stateful, bool $streaming): void
    {
        $requests = [];
        $model = $this->model($stateful, $streaming, $this->client($requests, [$this->success($streaming)]));
        iterator_to_array($model->stream([Message::user('Hello')]));
        $body = $this->body($requests[0]);
        self::assertSame($stateful === true, $body['store']);
        self::assertArrayNotHasKey('previous_response_id', $body);
    }

    #[DataProvider('modes')]
    public function testStatefulIsConstructionOnlyButOtherConfigUpdatesStillApply(?bool $stateful, bool $streaming): void
    {
        $requests = [];
        $model = $this->model($stateful, $streaming, $this->client($requests, [$this->success($streaming)]));
        $original = $model->getConfig();
        $model->updateConfig(['stateful' => $stateful !== true, 'modelId' => 'gpt-6-sol', 'params' => ['temperature' => 0.25]]);
        self::assertSame($stateful === true, $model->isStateful());
        self::assertSame($original['stateful'] ?? null, $model->getConfig()['stateful'] ?? null);
        iterator_to_array($model->stream([Message::user('Hello')]));
        self::assertSame('gpt-6-sol', $this->body($requests[0])['model']);
        self::assertSame(0.25, $this->body($requests[0])['temperature']);
        self::assertSame($stateful === true, $this->body($requests[0])['store']);
    }

    #[DataProvider('modes')]
    public function testModeOwnsStoreAndRuntimeStateWinsOverExplicitChainingWhenEnabled(?bool $stateful, bool $streaming): void
    {
        foreach (['params', 'additionalRequestFields'] as $source) {
            $requests = [];
            $config = [$source => ['store' => $stateful !== true, 'previous_response_id' => 'resp_explicit']];
            $model = $this->model($stateful, $streaming, $this->client($requests, [$this->success($streaming)]), $config);
            $original = $model->getConfig();
            iterator_to_array($model->stream([Message::user('Hello')], new StreamOptions(
                modelState: new StateStore(['response_id' => 'resp_runtime']),
            )));
            $body = $this->body($requests[0]);
            self::assertSame($stateful === true, $body['store']);
            self::assertSame($stateful === true ? 'resp_runtime' : 'resp_explicit', $body['previous_response_id']);
            self::assertSame($original, $model->getConfig());
        }
    }

    #[DataProvider('modes')]
    public function testCallerCanExplicitlySupplyAPreviousResponseWithoutRuntimeState(?bool $stateful, bool $streaming): void
    {
        $requests = [];
        $model = $this->model($stateful, $streaming, $this->client($requests, [$this->success($streaming)]), [
            'params' => ['previous_response_id' => 'resp_explicit'],
        ]);
        iterator_to_array($model->stream([Message::user('Hello')]));
        self::assertSame('resp_explicit', $this->body($requests[0])['previous_response_id']);
        self::assertSame($stateful === true, $this->body($requests[0])['store']);
    }

    #[DataProvider('modes')]
    public function testReplayAndStructuredOutputOptionsArePreservedInEitherMode(?bool $stateful, bool $streaming): void
    {
        $requests = [];
        $schema = ['type' => 'object', 'properties' => ['answer' => ['type' => 'integer']], 'required' => ['answer']];
        $model = $this->model($stateful, $streaming, $this->client($requests, [$this->success($streaming)]), [
            'cacheConfig' => new CacheConfig(ttl: '24h', cacheKey: 'cache-key'),
            'params' => ['temperature' => 0.25, 'metadata' => ['purpose' => 'replay']],
        ]);
        $original = $model->getConfig();
        iterator_to_array($model->stream([
            Message::user('First'),
            Message::assistant([new TextBlock('Answer'), new ToolUseBlock('lookup', 'call-1', ['q' => 'x'])]),
            Message::user([new ToolResultBlock('call-1', 'success', [new TextBlock('Result')]), new TextBlock('Follow up')]),
        ], new StreamOptions(
            systemPrompt: 'System',
            toolSpecs: [new ToolSpec('lookup', 'Look up.')],
            toolChoice: ToolChoice::tool('lookup'),
            modelState: new StateStore(['response_id' => 'resp_previous']),
            structuredOutput: new StructuredOutputRequest('answer', $schema),
            sessionId: 'session',
        )));
        $body = $this->body($requests[0]);
        self::assertSame([
            ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'First']]],
            ['role' => 'assistant', 'content' => 'Answer'],
            ['type' => 'function_call', 'call_id' => 'call-1', 'name' => 'lookup', 'arguments' => '{"q":"x"}'],
            ['type' => 'function_call_output', 'call_id' => 'call-1', 'output' => 'Result'],
            ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Follow up']]],
        ], $body['input']);
        self::assertSame('System', $body['instructions']);
        self::assertSame('lookup', $body['tools'][0]['name']);
        self::assertSame(['type' => 'function', 'name' => 'lookup'], $body['tool_choice']);
        self::assertSame(['type' => 'json_schema', 'name' => 'answer', 'schema' => $schema, 'strict' => true], $body['text']['format']);
        self::assertSame('cache-key', $body['prompt_cache_key']);
        self::assertSame('24h', $body['prompt_cache_retention']);
        self::assertSame(0.25, $body['temperature']);
        self::assertSame(['purpose' => 'replay'], $body['metadata']);
        self::assertSame($original, $model->getConfig());
    }

    public function testOnlyCreatedEventsExtractStreamingStateAndNeverInStatelessMode(): void
    {
        foreach ([false, true] as $stateful) {
            foreach (['response.completed', 'response.incomplete', 'response.failed'] as $terminal) {
                $requests = [];
                $state = new StateStore(['sentinel' => 'keep']);
                $events = [
                    ['type' => 'response.created', 'response' => ['id' => 'resp_created']],
                    ['type' => $terminal, 'response' => ['id' => 'resp_terminal', 'incomplete_details' => ['reason' => 'content_filter']]],
                ];
                $model = $this->model($stateful, true, $this->client($requests, [$this->sse($events)]));
                try {
                    iterator_to_array($model->stream([], new StreamOptions(modelState: $state)));
                    self::assertNotSame('response.failed', $terminal);
                } catch (ModelException $error) {
                    self::assertSame('response.failed', $terminal);
                    self::assertStringContainsString('stream failed', $error->getMessage());
                }
                self::assertSame($stateful ? 'resp_created' : null, $state->get('response_id'));
                self::assertSame('keep', $state->get('sentinel'));
            }
        }
    }

    public function testMissingCreatedEventsAndInvalidIdsDoNotOverwriteExistingState(): void
    {
        foreach ([null, '', 123] as $id) {
            $requests = [];
            $state = new StateStore(['response_id' => 'resp_existing']);
            $model = $this->model(true, true, $this->client($requests, [$this->sse([
                ['type' => 'response.created', 'response' => ['id' => $id]],
                ['type' => 'response.completed', 'response' => ['id' => 'resp_terminal']],
            ])]));
            iterator_to_array($model->stream([], new StreamOptions(modelState: $state)));
            self::assertSame('resp_existing', $state->get('response_id'));
        }
        $requests = [];
        $state = new StateStore();
        $model = $this->model(true, true, $this->client($requests, [$this->sse([
            ['type' => 'response.completed', 'response' => ['id' => 'resp_terminal']],
        ])]));
        iterator_to_array($model->stream([], new StreamOptions(modelState: $state)));
        self::assertFalse($state->has('response_id'));
    }

    public function testFailedDirectResponsesDoNotSaveAnId(): void
    {
        foreach ([false, true] as $stateful) {
            $requests = [];
            $state = new StateStore(['response_id' => 'resp_existing']);
            $model = $this->model($stateful, false, $this->client($requests, [new Response(200, [], Json::encode([
                'id' => 'resp_failed', 'status' => 'failed', 'error' => ['message' => 'Rejected request'],
            ]))]));
            try {
                iterator_to_array($model->stream([], new StreamOptions(modelState: $state)));
                self::fail('The failed response must surface.');
            } catch (ModelException $error) {
                self::assertStringContainsString('Rejected request', $error->getMessage());
            }
            self::assertSame('resp_existing', $state->get('response_id'));
        }
    }

    public function testDefaultStatelessAgentAcceptsAutoContextAndReplaysFullHistory(): void
    {
        $requests = [];
        $model = $this->model(null, false, $this->client($requests, [$this->success(false), $this->success(false)]));
        $agent = new Agent(new AgentConfig(
            $model,
            contextManager: 'auto',
            modelState: ['response_id' => 'stale-id'],
        ));
        self::assertSame('auto', $agent->contextManager()?->preset());
        self::assertSame('Done', $agent->invoke('First')->text());
        self::assertSame('Done', $agent->invoke('Second')->text());
        self::assertCount(4, $agent->messages());
        self::assertSame('stale-id', $agent->modelState->get('response_id'));
        $second = $this->body($requests[1]);
        self::assertFalse($second['store']);
        self::assertArrayNotHasKey('previous_response_id', $second);
        self::assertSame([
            ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'First']]],
            ['role' => 'assistant', 'content' => 'Done'],
            ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Second']]],
        ], $second['input']);
    }

    public function testExplicitStatefulModeStillRejectsClientSideContextManagement(): void
    {
        $requests = [];
        $model = $this->model(true, false, $this->client($requests, []));
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('stateful model');
        new Agent(new AgentConfig($model, contextManager: 'auto'));
    }

    public function testMantleUsesTheSameStatelessDefaultAndStatefulOptIn(): void
    {
        foreach ([null, true] as $stateful) {
            $requests = [];
            $config = ['streaming' => false];
            if ($stateful !== null) {
                $config['stateful'] = $stateful;
            }
            $model = new OpenAIResponsesModel(
                modelId: 'openai.gpt-6.1-sol',
                client: $this->client($requests, [$this->success(false)]),
                additionalConfig: $config,
                bedrockMantle: new BedrockMantleConfig(region: 'us-east-1', bearerToken: 'test-token'),
            );
            iterator_to_array($model->stream([]));
            self::assertSame($stateful === true, $this->body($requests[0])['store']);
            self::assertSame($stateful === true, $model->isStateful());
            self::assertSame('/openai/v1/responses', $requests[0]->getUri()->getPath());
        }
    }

    /** @param array<string, mixed> $config */
    private function model(?bool $stateful, bool $streaming, Client $client, array $config = []): OpenAIResponsesModel
    {
        if ($stateful !== null) {
            $config['stateful'] = $stateful;
        }

        return new OpenAIResponsesModel('test-key', client: $client, additionalConfig: ['streaming' => $streaming] + $config);
    }

    /**
     * @param list<RequestInterface> $requests
     * @param list<Response> $responses
     */
    private function client(array &$requests, array $responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        return new Client(['handler' => $stack]);
    }

    private function success(bool $streaming): Response
    {
        return $streaming ? $this->sse([
            ['type' => 'response.created', 'response' => ['id' => 'resp_created']],
            ['type' => 'response.output_text.delta', 'delta' => 'Done'],
            ['type' => 'response.output_text.done'],
            ['type' => 'response.completed', 'response' => ['id' => 'resp_terminal']],
        ]) : new Response(200, [], Json::encode([
            'id' => 'resp_direct', 'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Done']]]],
        ]));
    }

    /** @param list<array<string, mixed>> $events */
    private function sse(array $events): Response
    {
        $body = implode('', array_map(static fn(array $event): string => 'data: ' . Json::encode($event) . "\n\n", $events));

        return new Response(200, ['Content-Type' => 'text/event-stream'], $body);
    }

    /** @return array<string, mixed> */
    private function body(RequestInterface $request): array
    {
        return Json::decodeObject((string) $request->getBody());
    }
}
