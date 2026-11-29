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
use Strands\Exceptions\ModelException;
use Strands\Messages\Message;
use Strands\Models\OpenAIModel;
use Strands\Models\StreamOptions;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

final class CurrentOpenAIChatCompatibilityTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed>|null $expected
     */
    #[DataProvider('streamConfigs')]
    public function testChatStreamOptionsRespectTheEffectiveStreamingRequest(array $config, ?array $expected): void
    {
        $requests = [];
        $model = new OpenAIModel('test-key', client: self::client($requests), additionalConfig: $config);
        iterator_to_array($model->stream([Message::user('task')]), false);
        $body = self::body($requests[0]);

        if ($expected === null) {
            self::assertArrayNotHasKey('stream_options', $body);
        } else {
            self::assertSame($expected, $body['stream_options']);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, ?array<string, mixed>}> */
    public static function streamConfigs(): iterable
    {
        yield 'usage is requested by default' => [[], ['include_usage' => true]];
        yield 'null opts out through params' => [['params' => ['stream_options' => null]], null];
        yield 'null opts out through legacy config' => [['streamOptions' => null], null];
        yield 'params takes precedence' => [['params' => ['stream_options' => ['include_obfuscation' => false]]], ['include_obfuscation' => false]];
        yield 'effective nonstream removes options' => [['params' => ['stream' => false, 'stream_options' => ['include_usage' => true]]], null];
        yield 'effective stream adds defaults' => [['streaming' => false, 'params' => ['stream' => true]], ['include_usage' => true]];
    }

    #[DataProvider('toolRequests')]
    public function testChatToolReasoningLimitUsesTheRequestedModelAndActualEndpoint(
        string $base,
        ?string $preset,
        bool $tools,
        ?string $expected,
    ): void {
        $requests = [];
        $config = $preset === null ? [] : ['params' => ['reasoning_effort' => $preset]];
        $model = new OpenAIModel('test-key', 'gpt-5.6-sol', self::client($requests, base: $base), $config);
        $options = new StreamOptions(toolSpecs: $tools ? [new ToolSpec('lookup', 'Lookup')] : []);

        iterator_to_array($model->stream([Message::user('task')], $options), false);

        self::assertSame($expected, self::body($requests[0])['reasoning_effort'] ?? null);
    }

    /** @return iterable<string, array{string, ?string, bool, ?string}> */
    public static function toolRequests(): iterable
    {
        yield 'OpenAI automatic limit' => ['https://api.openai.com', null, true, 'none'];
        yield 'Bedrock Mantle automatic limit' => ['https://bedrock-mantle.us-east-1.api.aws', null, true, 'none'];
        yield 'explicit reasoning is preserved' => ['https://api.openai.com', 'medium', true, 'medium'];
        yield 'OpenAI without tools' => ['https://api.openai.com', null, false, null];
        yield 'custom endpoint' => ['https://api.openai.com.example.test', null, true, null];
    }

    public function testChatToolRejectionIdentifiesTheResponsesAdapter(): void
    {
        $requests = [];
        $response = new Response(400, [], '{"error":{"message":"Tool use is unavailable with this reasoning effort","param":"reasoning_effort"}}');
        $model = new OpenAIModel('test-key', 'gpt-6.2-sol', self::client($requests, $response));

        try {
            iterator_to_array($model->stream([Message::user('task')], new StreamOptions(toolSpecs: [new ToolSpec('lookup', 'Lookup')])), false);
            self::fail('The provider should reject the unsupported request.');
        } catch (ModelException $error) {
            self::assertStringContainsString('Use OpenAIResponsesModel', $error->getMessage());
        }
        self::assertCount(1, $requests);
        self::assertArrayNotHasKey('reasoning_effort', self::body($requests[0]));
    }

    /** @param list<RequestInterface> $requests */
    private static function client(array &$requests, ?Response $response = null, string $base = 'https://api.openai.com'): Client
    {
        $response ??= new Response(200, [], '{"choices":[{"message":{"content":"ok"},"finish_reason":"stop"}]}');
        $stack = HandlerStack::create(new MockHandler([$response]));
        $stack->push(Middleware::tap(static function (RequestInterface $request) use (&$requests): void {
            $requests[] = $request;
        }));

        return new Client(['handler' => $stack, 'base_uri' => $base]);
    }

    /** @return array<string, mixed> */
    private static function body(RequestInterface $request): array
    {
        return Json::decodeObject((string) $request->getBody());
    }
}
