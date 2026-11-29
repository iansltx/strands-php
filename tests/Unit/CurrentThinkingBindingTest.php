<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Exceptions\ContextWindowOverflowError;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelThrottledError;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockModel;
use Strands\Models\Model;
use Strands\Models\StreamResult;
use Strands\Support\Json;

final class CurrentThinkingBindingTest extends TestCase
{
    private const string BETA = 'thinking-binding-controls-2026-08-01';
    private const string BINDING_ERROR = 'messages.1.content.0: Invalid `signature` in `thinking` block. The block is bound to a different conversation.';

    /** @return iterable<string, array{string, bool}> */
    public static function providers(): iterable
    {
        foreach (['anthropic', 'bedrock'] as $provider) {
            foreach ([false, true] as $streaming) {
                yield $provider . ($streaming ? ' streaming' : ' direct') => [$provider, $streaming];
            }
        }
    }

    #[DataProvider('providers')]
    public function testBindingRetryIsStickyWithoutMutatingCallerSettings(string $provider, bool $streaming): void
    {
        $requests = [];
        $client = $this->client($requests, [
            $this->error($provider, 400, 'ValidationException', str_repeat('History prefix. ', 20) . self::BINDING_ERROR),
            $this->success($provider, $streaming),
            $this->success($provider, $streaming),
        ], ['Anthropic-Beta' => 'client-beta', 'X-Client' => 'client-value']);
        $fields = ['thinking' => ['type' => 'adaptive', 'budget_tokens' => 1024], 'unrelated' => ['keep' => true]];
        if ($provider === 'anthropic') {
            $fields['extra_headers'] = ['Anthropic-Beta' => 'request-beta', 'X-Request' => 'request-value'];
        } else {
            $fields['anthropic_beta'] = ['other-beta'];
        }
        $model = $this->model($provider, $streaming, $client, $fields, ['includeToolResultStatus' => false]);
        $config = $model->getConfig();
        $messages = [
            Message::user('Hello'),
            Message::assistant([new ReasoningBlock('thinking', 'signature'), new ToolUseBlock('lookup', 'call-1', [])]),
            Message::user(new ToolResultBlock('call-1', 'success', [new TextBlock('Result')])),
        ];
        $stream = $model->streamAggregated($messages);
        iterator_to_array($stream, false);
        self::assertSame('Done', $stream->getReturn()->message->text());
        self::assertCount(2, $requests);
        $first = $this->body($requests[0]);
        $retry = $this->body($requests[1]);
        $expected = $first;
        if ($provider === 'anthropic') {
            $expected['thinking']['block_binding'] = ['prefix_mismatch_behavior' => 'drop_block'];
            self::assertSame('request-beta', $requests[0]->getHeaderLine('anthropic-beta'));
            self::assertSame('request-beta,' . self::BETA, $requests[1]->getHeaderLine('anthropic-beta'));
            self::assertSame('request-value', $requests[1]->getHeaderLine('X-Request'));
            self::assertArrayNotHasKey('extra_headers', $retry);
        } else {
            $expected['additionalModelRequestFields']['thinking']['block_binding'] = ['prefix_mismatch_behavior' => 'drop_block'];
            $expected['additionalModelRequestFields']['anthropic_beta'][] = self::BETA;
            self::assertArrayNotHasKey('status', $first['messages'][2]['content'][0]['toolResult']);
            self::assertStringEndsWith($streaming ? '/converse-stream' : '/converse', $requests[1]->getUri()->getPath());
        }
        self::assertSame($expected, $retry);
        self::assertSame('client-value', $requests[1]->getHeaderLine('X-Client'));
        self::assertSame($requests[0]->getUri()->getPath(), $requests[1]->getUri()->getPath());
        $stream = $model->streamAggregated($messages);
        iterator_to_array($stream, false);
        self::assertCount(3, $requests);
        self::assertSame($retry, $this->body($requests[2]));
        self::assertSame($requests[1]->getHeaderLine('anthropic-beta'), $requests[2]->getHeaderLine('anthropic-beta'));
        self::assertSame($config, $model->getConfig());
    }

    /** @return iterable<string, array{string|list<string>, string}> */
    public static function clientBetas(): iterable
    {
        yield 'string' => ['client-beta', 'client-beta,' . self::BETA];
        yield 'list' => [['first', 'second'], 'first,second,' . self::BETA];
        yield 'trimmed and already present' => [' first, ' . self::BETA . ', ,second ', 'first,' . self::BETA . ',second'];
        yield 'empty' => ['', self::BETA];
    }

    /** @param string|list<string> $configured */
    #[DataProvider('clientBetas')]
    public function testAnthropicCarriesClientDefaultBetasIntoTheRetry(string|array $configured, string $expected): void
    {
        foreach ([false, true] as $streaming) {
            $requests = [];
            $client = $this->client($requests, [$this->error('anthropic'), $this->success('anthropic', $streaming)], [
                'Anthropic-Beta' => $configured,
            ]);
            $this->consume($this->model('anthropic', $streaming, $client));
            self::assertSame($expected, $requests[1]->getHeaderLine('anthropic-beta'));
            self::assertSame(1, substr_count($requests[1]->getHeaderLine('anthropic-beta'), self::BETA));
        }
    }

    public function testAnthropicConfiguredBetasTakePrecedenceOverClientDefaults(): void
    {
        $requests = [];
        $client = $this->client($requests, [$this->error('anthropic'), $this->success('anthropic', false)], [
            'anthropic-beta' => 'client-beta',
        ]);
        $model = $this->model('anthropic', false, $client, overrides: ['betas' => ['configured-beta', self::BETA]]);
        $this->consume($model);
        self::assertSame('configured-beta,' . self::BETA, $requests[0]->getHeaderLine('anthropic-beta'));
        self::assertSame('configured-beta,' . self::BETA, $requests[1]->getHeaderLine('anthropic-beta'));
        self::assertArrayNotHasKey('betas', $this->body($requests[1]));
    }

    /** @return iterable<string, array{string, bool, array<string, mixed>}> */
    public static function callerThinkingSettings(): iterable
    {
        $settings = [
            'missing' => [],
            'null thinking' => ['thinking' => null],
            'string thinking' => ['thinking' => 'adaptive'],
            'list thinking' => ['thinking' => ['adaptive']],
            'explicit error' => ['thinking' => ['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'error']]],
            'explicit drop' => ['thinking' => ['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']]],
            'explicit null' => ['thinking' => ['type' => 'adaptive', 'block_binding' => null]],
            'explicit false' => ['thinking' => ['type' => 'adaptive', 'block_binding' => false]],
        ];
        foreach (self::providers() as $name => [$provider, $streaming]) {
            foreach ($settings as $setting => $fields) {
                yield $name . ' ' . $setting => [$provider, $streaming, $fields];
            }
        }
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('callerThinkingSettings')]
    public function testUnchangeableThinkingDoesNotRetry(string $provider, bool $streaming, array $fields): void
    {
        $requests = [];
        $model = $this->model($provider, $streaming, $this->client($requests, [
            $this->error($provider), $this->success($provider, $streaming),
        ]), $fields);
        $this->assertFailure($model, ModelException::class, 'bound to a different conversation');
        self::assertCount(1, $requests);
        self::assertSame($fields['thinking'] ?? null, $this->thinking($provider, $requests[0]));
    }

    #[DataProvider('providers')]
    public function testNonBindingErrorsAreNotRetriedOrRemembered(string $provider, bool $streaming): void
    {
        foreach (
            [
            [400, 'ValidationException', 'Invalid signature, but not a conversation binding error.'],
            [500, 'InternalServerException', self::BINDING_ERROR],
            [429, 'ThrottlingException', self::BINDING_ERROR],
            [400, 'InternalServerException', $provider === 'bedrock' ? self::BINDING_ERROR : 'Unrelated bad request.'],
            [400, null, $provider === 'bedrock' ? self::BINDING_ERROR : 'Unrelated bad request.'],
            ] as [$status, $code, $message]
        ) {
            $requests = [];
            $model = $this->model($provider, $streaming, $this->client($requests, [
                $this->error($provider, $status, $code, $message), $this->success($provider, $streaming),
            ]));
            $this->assertFailure($model, ModelException::class, $message);
            self::assertCount(1, $requests);
            $this->consume($model);
            self::assertCount(2, $requests);
            self::assertSame(['type' => 'adaptive'], $this->thinking($provider, $requests[1]));
        }
    }

    #[DataProvider('providers')]
    public function testASecondBindingErrorIsNotRetriedEvenWithAnOverriddenWireModel(string $provider, bool $streaming): void
    {
        $requests = [];
        $fields = ['thinking' => ['type' => 'adaptive']];
        if ($provider === 'anthropic') {
            $fields['model'] = 'wire-model-override';
        }
        $model = $this->model($provider, $streaming, $this->client($requests, [
            $this->error($provider), $this->error($provider), $this->success($provider, $streaming),
        ]), $fields);
        $this->assertFailure($model, ModelException::class, 'bound to a different conversation');
        self::assertCount(2, $requests);
        $this->consume($model);
        self::assertCount(3, $requests);
        $thinking = $this->thinking($provider, $requests[2]);
        self::assertIsArray($thinking);
        self::assertSame(['prefix_mismatch_behavior' => 'drop_block'], $thinking['block_binding']);
    }

    #[DataProvider('providers')]
    public function testRetryErrorsAreMappedWithoutAnotherAttempt(string $provider, bool $streaming): void
    {
        foreach (
            [
            [429, 'ThrottlingException', 'Rate limit exceeded', ModelThrottledError::class],
            [400, 'ValidationException', 'Input is too long for requested model', ContextWindowOverflowError::class],
            ] as [$status, $code, $message, $expected]
        ) {
            $requests = [];
            $model = $this->model($provider, $streaming, $this->client($requests, [
                $this->error($provider), $this->error($provider, $status, $code, $message), $this->success($provider, $streaming),
            ]));
            $this->assertFailure($model, $expected, $message);
            self::assertCount(2, $requests);
        }
    }

    #[DataProvider('providers')]
    public function testStickyRecoveryOnlyAppliesToTheRememberedConfiguredModel(string $provider, bool $streaming): void
    {
        $requests = [];
        $model = $this->model($provider, $streaming, $this->client($requests, [
            $this->error($provider), $this->success($provider, $streaming),
            $this->success($provider, $streaming), $this->success($provider, $streaming),
        ]));
        $originalModel = $model->modelId();
        $this->consume($model);
        $model->updateConfig(['modelId' => 'another-model', 'maxTokens' => 1024]);
        $this->consume($model);
        self::assertSame(['type' => 'adaptive'], $this->thinking($provider, $requests[2]));
        $model->updateConfig(['modelId' => $originalModel]);
        $this->consume($model);
        $thinking = $this->thinking($provider, $requests[3]);
        self::assertIsArray($thinking);
        self::assertSame(['prefix_mismatch_behavior' => 'drop_block'], $thinking['block_binding']);
    }

    #[DataProvider('providers')]
    public function testStickyRecoveryStillHonorsNewCallerBindingSettings(string $provider, bool $streaming): void
    {
        $requests = [];
        $model = $this->model($provider, $streaming, $this->client($requests, [
            $this->error($provider), $this->success($provider, $streaming), $this->success($provider, $streaming),
        ]));
        $this->consume($model);
        $thinking = ['type' => 'adaptive', 'block_binding' => null];
        $model->updateConfig([$provider === 'anthropic' ? 'params' : 'additionalRequestFields' => ['thinking' => $thinking]]);
        $this->consume($model);
        self::assertSame($thinking, $this->thinking($provider, $requests[2]));
    }

    public function testBedrockDoesNotDuplicateItsExistingBindingBetaAndRecognizesNamespacedErrorCodes(): void
    {
        $requests = [];
        $model = $this->model('bedrock', false, $this->client($requests, [
            new Response(400, [], Json::encode(['__type' => 'com.amazonaws.bedrock#ValidationException', 'message' => self::BINDING_ERROR])),
            $this->success('bedrock', false),
        ]), ['thinking' => ['type' => 'adaptive'], 'anthropic_beta' => ['other', self::BETA]]);
        $this->consume($model);
        self::assertSame(['other', self::BETA], $this->body($requests[1])['additionalModelRequestFields']['anthropic_beta']);
    }

    public function testBedrockRetryReSignsTheChangedPayload(): void
    {
        $requests = [];
        $model = new BedrockModel(
            region: 'us-east-1',
            accessKeyId: 'test-access',
            secretAccessKey: 'test-secret',
            client: $this->client($requests, [$this->error('bedrock'), $this->success('bedrock', false)]),
            additionalConfig: ['streaming' => false, 'additionalRequestFields' => ['thinking' => ['type' => 'adaptive']]],
            apiKey: '',
        );
        $this->consume($model);
        self::assertStringStartsWith('AWS4-HMAC-SHA256 ', $requests[0]->getHeaderLine('Authorization'));
        self::assertNotSame($requests[0]->getHeaderLine('Authorization'), $requests[1]->getHeaderLine('Authorization'));
    }

    #[DataProvider('providers')]
    public function testRecoveryUsesTheFinalCallerOverriddenRequestFields(string $provider, bool $streaming): void
    {
        $requests = [];
        $thinking = ['type' => 'enabled', 'budget_tokens' => 512];
        $overrides = $provider === 'anthropic'
            ? ['additionalRequestFields' => ['thinking' => $thinking, 'extra_headers' => ['anthropic-beta' => 'override-beta']]]
            : ['additionalArgs' => ['additionalModelRequestFields' => ['thinking' => $thinking, 'other' => 'preserved']]];
        $model = $this->model($provider, $streaming, $this->client($requests, [
            $this->error($provider), $this->success($provider, $streaming), $this->success($provider, $streaming),
        ]), overrides: $overrides);
        $config = $model->getConfig();
        $this->consume($model);
        self::assertSame($thinking, $this->thinking($provider, $requests[0]));
        $thinking['block_binding'] = ['prefix_mismatch_behavior' => 'drop_block'];
        self::assertSame($thinking, $this->thinking($provider, $requests[1]));
        $this->consume($model);
        self::assertSame($this->body($requests[1]), $this->body($requests[2]));
        self::assertSame($config, $model->getConfig());
    }

    public function testAnthropicNativeTokenCountingUsesStickyHeadersWithoutPuttingThemInJson(): void
    {
        $requests = [];
        $model = $this->model('anthropic', false, $this->client($requests, [
            $this->error('anthropic'), $this->success('anthropic', false), new Response(200, [], '{"input_tokens":17}'),
        ], ['Anthropic-Beta' => 'client-beta']), [
            'thinking' => ['type' => 'adaptive'], 'extra_headers' => ['X-Request' => 'preserved'],
        ], overrides: ['useNativeTokenCount' => true]);
        $this->consume($model);
        self::assertSame(17, $model->countTokens([Message::user('Hello')]));
        self::assertSame('/v1/messages/count_tokens', $requests[2]->getUri()->getPath());
        self::assertSame('client-beta,' . self::BETA, $requests[2]->getHeaderLine('anthropic-beta'));
        self::assertSame('preserved', $requests[2]->getHeaderLine('X-Request'));
        $body = $this->body($requests[2]);
        self::assertArrayNotHasKey('extra_headers', $body);
        self::assertArrayNotHasKey('max_tokens', $body);
        self::assertArrayNotHasKey('stream', $body);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $overrides
     */
    private function model(
        string $provider,
        bool $streaming,
        Client $client,
        array $fields = ['thinking' => ['type' => 'adaptive']],
        array $overrides = [],
    ): Model {
        $config = array_replace([
            'streaming' => $streaming,
            $provider === 'anthropic' ? 'params' : 'additionalRequestFields' => $fields,
        ], $overrides);

        return $provider === 'anthropic'
            ? new AnthropicModel('test-key', 'claude-sonnet-5-5', $client, $config)
            : new BedrockModel('anthropic.claude-sonnet-5-5', region: 'us-east-1', client: $client, additionalConfig: $config, apiKey: 'test-key');
    }

    /**
     * @param list<RequestInterface> $requests
     * @param list<Response> $responses
     * @param array<string, string|list<string>> $headers
     */
    private function client(array &$requests, array $responses, array $headers = []): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        return new Client(['handler' => $stack, 'headers' => $headers]);
    }

    private function error(
        string $provider,
        int $status = 400,
        ?string $code = 'ValidationException',
        string $message = self::BINDING_ERROR,
    ): Response {
        if ($provider === 'anthropic') {
            return new Response($status, [], Json::encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => $message]]));
        }

        return new Response($status, $code === null ? [] : ['x-amzn-errortype' => $code], Json::encode([
            'message' => $message,
        ]));
    }

    private function success(string $provider, bool $streaming): Response
    {
        if (!$streaming) {
            $payload = $provider === 'anthropic'
                ? ['content' => [['type' => 'text', 'text' => 'Done']], 'stop_reason' => 'end_turn']
                : ['output' => ['message' => ['role' => 'assistant', 'content' => [['text' => 'Done']]]], 'stopReason' => 'end_turn'];

            return new Response(200, [], Json::encode($payload));
        }
        $events = $provider === 'anthropic' ? [
            ['type' => 'message_start', 'message' => ['role' => 'assistant']],
            ['type' => 'content_block_start', 'content_block' => ['type' => 'text']],
            ['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => 'Done']],
            ['type' => 'content_block_stop'],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn']],
        ] : [
            ['messageStart' => ['role' => 'assistant']],
            ['contentBlockStart' => ['start' => []]],
            ['contentBlockDelta' => ['delta' => ['text' => 'Done']]],
            ['contentBlockStop' => []],
            ['messageStop' => ['stopReason' => 'end_turn']],
        ];
        $body = implode('', array_map(static fn(array $event): string => 'data: ' . Json::encode($event) . "\n\n", $events));

        return new Response(200, ['Content-Type' => 'text/event-stream'], $body);
    }

    /** @return array<string, mixed> */
    private function body(RequestInterface $request): array
    {
        return Json::decodeObject((string) $request->getBody());
    }

    /** @return array<string, mixed>|string|null */
    private function thinking(string $provider, RequestInterface $request): array|string|null
    {
        $body = $this->body($request);

        return $provider === 'anthropic' ? ($body['thinking'] ?? null) : ($body['additionalModelRequestFields']['thinking'] ?? null);
    }

    private function consume(Model $model): StreamResult
    {
        $stream = $model->streamAggregated([Message::user('Hello')]);
        iterator_to_array($stream, false);

        return $stream->getReturn();
    }

    /** @param class-string<ModelException> $expected */
    private function assertFailure(Model $model, string $expected, string $message): void
    {
        try {
            $this->consume($model);
            self::fail('The provider error must surface.');
        } catch (ModelException $error) {
            self::assertInstanceOf($expected, $error);
            self::assertStringContainsString($message, $error->getMessage());
            self::assertInstanceOf(RequestException::class, $error->getPrevious());
        }
    }
}
