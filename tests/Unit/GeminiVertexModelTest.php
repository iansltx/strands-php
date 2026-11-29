<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Harness\ModelResolver;
use Strands\Messages\Message;
use Strands\Models\GeminiModel;
use Strands\Models\GeminiVertexConfig;
use Strands\Models\StreamOptions;
use Strands\Support\Json;
use Strands\Tools\ToolChoice;
use Strands\Tools\ToolSpec;

final class GeminiVertexModelTest extends TestCase
{
    public function testRegionalVertexAiUsesCloudPathsForStreamingAndTokenCounts(): void
    {
        $history = [];
        $client = self::client($history, [
            new Response(200, [], '{"totalTokens":5}'),
            new Response(200, ['Content-Type' => 'text/event-stream'], 'data: ' . self::reply() . "\n\n"),
        ]);
        $model = new GeminiModel(modelId: 'gemini-test', client: $client, additionalConfig: [
            'geminiTools' => [['googleSearch' => new \stdClass()]],
            'params' => [
                'temperature' => 0.5,
                'tool_config' => ['include_server_side_tool_invocations' => true],
                'cached_content' => 'project-cache',
            ],
            'useNativeTokenCount' => true,
        ], vertex: new GeminiVertexConfig(project: 'test-project', location: 'us-central1', accessToken: 'test-access-token'));

        $messages = [Message::user('hello')];
        self::assertSame(5, $model->countTokens($messages));
        $stream = $model->streamAggregated($messages, new StreamOptions(
            toolSpecs: [new ToolSpec('run', 'Run a command.', ['type' => 'object'])],
            toolChoice: ToolChoice::tool('run'),
        ));
        iterator_to_array($stream, false);
        self::assertSame('ready', $stream->getReturn()->message->text());
        $base = 'https://us-central1-aiplatform.googleapis.com/v1/projects/test-project/locations/us-central1/publishers/google/models/gemini-test';
        self::assertSame($base . ':countTokens', (string) $history[0]['request']->getUri());
        self::assertSame($base . ':streamGenerateContent?alt=sse', (string) $history[1]['request']->getUri());
        foreach ($history as $entry) {
            self::assertSame('Bearer test-access-token', $entry['request']->getHeaderLine('Authorization'));
        }
        $body = Json::decodeObject((string) $history[1]['request']->getBody());
        self::assertSame(['functionCallingConfig' => ['mode' => 'ANY', 'allowedFunctionNames' => ['run']]], $body['toolConfig']);
        self::assertSame(['temperature' => 0.5], $body['generationConfig']);
        self::assertSame('project-cache', $body['cachedContent']);
        self::assertArrayNotHasKey('temperature', $body);
        self::assertCount(2, $body['tools']);
        self::assertSame(['type' => 'object'], $body['tools'][1]['functionDeclarations'][0]['parametersJsonSchema']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHarnessDiscoversApplicationDefaultCredentialsAndReusesTheToken(): void
    {
        $credentialsFile = tempnam(sys_get_temp_dir(), 'strands-adc-');
        self::assertIsString($credentialsFile);
        try {
            file_put_contents($credentialsFile, Json::encode([
                'type' => 'authorized_user',
                'client_id' => 'test-client',
                'client_secret' => 'test-client-secret',
                'refresh_token' => 'test-refresh-token',
                'quota_project_id' => 'test-quota',
            ]));
            putenv('GOOGLE_GENAI_USE_ENTERPRISE');
            putenv('GOOGLE_GENAI_USE_VERTEXAI=true');
            putenv('GOOGLE_CLOUD_PROJECT=test-project');
            putenv('GOOGLE_CLOUD_LOCATION');
            putenv('GOOGLE_CLOUD_QUOTA_PROJECT');
            putenv('GOOGLE_API_KEY=developer-key');
            putenv('GOOGLE_APPLICATION_CREDENTIALS=' . $credentialsFile);
            $history = [];
            $sse = static fn (): Response => new Response(200, ['content-type' => 'text/event-stream'], 'data: ' . self::reply() . "\n\n");
            $client = self::client($history, [
                new Response(200, [], '{"access_token":"test-token","expires_in":3600}'), $sse(), $sse(),
            ]);
            $model = ModelResolver::resolve('google/gemini-test', 'off', client: $client);

            for ($turn = 0; $turn < 2; $turn++) {
                $stream = $model->streamAggregated([Message::user('hello')]);
                iterator_to_array($stream, false);
                self::assertSame('ready', $stream->getReturn()->message->text());
            }

            self::assertCount(3, $history);
            self::assertSame('oauth2.googleapis.com', $history[0]['request']->getUri()->getHost());
            $request = $history[1]['request'];
            self::assertSame('https://aiplatform.googleapis.com/v1/projects/test-project/locations/global/publishers/google/models/gemini-test:streamGenerateContent?alt=sse', (string) $request->getUri());
            self::assertSame('Bearer test-token', $request->getHeaderLine('Authorization'));
            self::assertSame('test-quota', $request->getHeaderLine('x-goog-user-project'));
            self::assertFalse($request->hasHeader('x-goog-api-key'));
        } finally {
            unlink($credentialsFile);
        }
    }

    public function testVertexExpressModeUsesAKeyWithTheGlobalPublisherPath(): void
    {
        $history = [];
        $model = new GeminiModel(
            apiKey: 'vertex-key',
            modelId: 'gemini-test',
            client: self::client($history, [new Response(200, [], self::reply())]),
            additionalConfig: ['streaming' => false],
            vertex: new GeminiVertexConfig(),
        );
        iterator_to_array($model->stream([Message::user('hello')]), false);

        $request = $history[0]['request'];
        self::assertSame('https://aiplatform.googleapis.com/v1/publishers/google/models/gemini-test:generateContent', (string) $request->getUri());
        self::assertSame('vertex-key', $request->getHeaderLine('x-goog-api-key'));
        self::assertFalse($request->hasHeader('Authorization'));
    }

    private static function reply(): string
    {
        return '{"candidates":[{"content":{"parts":[{"text":"ready"}]},"finishReason":"STOP"}]}';
    }

    /**
     * @param list<array{request: RequestInterface}> $history
     * @param list<Response> $responses
     */
    private static function client(array &$history, array $responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$history): RequestInterface {
            $history[] = ['request' => $request];

            return $request;
        }));

        return new Client(['handler' => $stack]);
    }
}
