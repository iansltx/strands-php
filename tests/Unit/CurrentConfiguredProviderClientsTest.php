<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Harness\ModelResolver;
use Strands\Messages\Message;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockMantleConfig;
use Strands\Models\OpenAIModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Support\Json;

final class CurrentConfiguredProviderClientsTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function providers(): iterable
    {
        yield 'Chat' => ['chat', 'Authorization', 'Bearer configured'];
        yield 'Responses' => ['responses', 'Authorization', 'Bearer configured'];
        yield 'Anthropic' => ['anthropic', 'x-api-key', 'configured'];
    }

    #[DataProvider('providers')]
    public function testConfiguredClientAuthenticatesAndExplicitKeyOverridesTheClient(string $provider, string $header, string $value): void
    {
        $history = [];
        $client = self::client($history, 2, [$header => $value]);
        $env = $provider === 'anthropic' ? 'ANTHROPIC_API_KEY' : 'OPENAI_API_KEY';
        $previous = getenv($env);
        putenv($env . '=environment');
        try {
            foreach ([null, 'explicit'] as $apiKey) {
                $model = match ($provider) {
                    'chat' => new OpenAIModel(apiKey: $apiKey, client: $client, additionalConfig: ['streaming' => false]),
                    'responses' => new OpenAIResponsesModel(apiKey: $apiKey, client: $client, additionalConfig: ['streaming' => false]),
                    default => new AnthropicModel(apiKey: $apiKey, client: $client, additionalConfig: ['streaming' => false]),
                };
                $stream = $model->streamAggregated([Message::user('hello')]);
                iterator_to_array($stream, false);
                self::assertSame('ready', $stream->getReturn()->message->text());
            }
        } finally {
            putenv($previous === false ? $env : $env . '=' . $previous);
        }
        self::assertSame($value, $history[0]['request']->getHeaderLine($header));
        self::assertSame($provider === 'anthropic' ? 'explicit' : 'Bearer explicit', $history[1]['request']->getHeaderLine($header));
    }

    #[DataProvider('providers')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDirectProviderEnvironmentRoutesGenerationAndCountingThroughTheGateway(
        string $provider,
        string $header,
        string $value,
    ): void {
        $anthropic = $provider === 'anthropic';
        $env = $anthropic ? 'ANTHROPIC' : 'OPENAI';
        putenv($env . '_BASE_URL=https://gateway.example/tenant' . ($anthropic ? '' : '/v1') . '/?key=test');
        $apiKey = $anthropic ? $value : substr($value, strlen('Bearer '));
        putenv($env . '_API_KEY=' . $apiKey);
        $config = ['streaming' => false, 'useNativeTokenCount' => true];
        $model = match ($provider) {
            'chat' => new OpenAIModel(additionalConfig: $config),
            'responses' => new OpenAIResponsesModel(additionalConfig: $config),
            default => new AnthropicModel(additionalConfig: $config),
        };

        $client = new \ReflectionProperty($model, 'client')->getValue($model);
        self::assertInstanceOf(Client::class, $client);
        $stack = $client->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $stack);
        $mock = new MockHandler([new Response(200, [], Json::encode([
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'ready'], 'finish_reason' => 'stop']],
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'ready']]]],
            'content' => [['type' => 'text', 'text' => 'ready']],
            'stop_reason' => 'end_turn',
        ])), new Response(200, [], '{"input_tokens":7}')]);
        $stack->setHandler($mock);
        $messages = [Message::user('hello')];
        $stream = $model->streamAggregated($messages);
        iterator_to_array($stream, false);
        self::assertSame('ready', $stream->getReturn()->message->text());
        $path = match ($provider) {
            'chat' => '/tenant/v1/chat/completions',
            'responses' => '/tenant/v1/responses',
            default => '/tenant/v1/messages',
        };
        $request = $mock->getLastRequest();
        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertSame('https://gateway.example' . $path . '?key=test', (string) $request->getUri());
        self::assertSame($value, $request->getHeaderLine($header));
        if ($provider !== 'chat') {
            self::assertSame(7, $model->countTokens($messages));
            $request = $mock->getLastRequest();
            self::assertInstanceOf(RequestInterface::class, $request);
            $action = $anthropic ? '/count_tokens' : '/input_tokens';
            self::assertSame('https://gateway.example' . $path . $action . '?key=test', (string) $request->getUri());
        }

        $harnessProvider = $anthropic ? 'anthropic' : 'openai';
        self::assertSame('local-model', ModelResolver::resolveWebFetch($harnessProvider . '/local-model')->modelId());
        self::assertSame('explicit-fetch', ModelResolver::resolveWebFetch(
            $harnessProvider . '/local-model',
            $harnessProvider . '/explicit-fetch',
        )->modelId());
    }

    /** @return iterable<string, array{bool}> */
    public static function mantleApis(): iterable
    {
        yield 'Chat' => [false];
        yield 'Responses' => [true];
    }

    #[DataProvider('mantleApis')]
    public function testMantleReevaluatesPathsForUpdatedModelIds(bool $responses): void
    {
        $history = [];
        $client = self::client($history, 4);
        $startModel = 'google.gemma-3-27b';
        $bedrock = new BedrockMantleConfig(region: 'us-east-1', bearerToken: 'fixture');
        $model = $responses
            ? new OpenAIResponsesModel(modelId: $startModel, client: $client, additionalConfig: ['streaming' => false], bedrockMantle: $bedrock)
            : new OpenAIModel(modelId: $startModel, client: $client, additionalConfig: ['streaming' => false], bedrockMantle: $bedrock);
        $sequence = [
            $startModel => '/v1',
            'openai.gpt-6.2' => '/openai/v1',
            'openai.gpt-6.2-sol' => '/openai/v1',
            'openai.gpt-oss-120b' => '/v1',
        ];
        $index = 0;
        foreach ($sequence as $id => $path) {
            $model->updateConfig(['modelId' => $id]);
            iterator_to_array($model->streamAggregated([Message::user('hello')]), false);
            $request = $history[$index++]['request'];
            self::assertSame($path . ($responses ? '/responses' : '/chat/completions'), $request->getUri()->getPath());
            self::assertSame($id, Json::decodeObject((string) $request->getBody())['model']);
            self::assertSame('Bearer fixture', $request->getHeaderLine('authorization'));
        }
    }

    /**
     * @param list<array{request: RequestInterface}> $history
     * @param array<string, string> $headers
     */
    private static function client(array &$history, int $calls, array $headers = []): Client
    {
        $response = Json::encode([
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'ready'], 'finish_reason' => 'stop']],
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'ready']]]],
            'content' => [['type' => 'text', 'text' => 'ready']],
            'stop_reason' => 'end_turn',
        ]);
        $responses = [];
        for ($index = 0; $index < $calls; $index++) {
            $responses[] = new Response(200, [], $response);
        }
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$history): RequestInterface {
            $history[] = ['request' => $request];

            return $request;
        }));

        return new Client(['handler' => $handler, 'headers' => $headers]);
    }
}
