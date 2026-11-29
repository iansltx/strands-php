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
use Strands\Exceptions\ConfigurationException;
use Strands\Messages\DocumentBlock;
use Strands\Messages\InjectedBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockInvokeModelConfig;
use Strands\Support\Json;

final class CurrentAnthropicVersionTest extends TestCase
{
    /** @param array<string, mixed> $config */
    #[DataProvider('removedSamplingConfigurations')]
    public function testModernSamplingParametersFailBeforeTheRequest(array $config, string $parameter): void
    {
        $history = [];
        $model = new AnthropicModel('test', client: self::client($history), additionalConfig: $config);

        try {
            iterator_to_array($model->stream([Message::user('hi')]));
            self::fail('Removed sampling parameters were accepted.');
        } catch (ConfigurationException $exception) {
            self::assertStringContainsString($parameter, $exception->getMessage());
            self::assertSame([], $history);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function removedSamplingConfigurations(): iterable
    {
        yield 'top-level configuration' => [['topP' => 1], 'top_p'];
        yield 'native params' => [['params' => ['temperature' => 1]], 'temperature'];
        yield 'extra body' => [['params' => ['extra_body' => ['top_k' => 1]]], 'top_k'];
        yield 'future version' => [['anthropicVersion' => '2026-11-01', 'temperature' => 0], 'temperature'];
    }

    public function testRequestHeaderCanPinTheLegacyVersionAndExtraBodyIsMerged(): void
    {
        $history = [];
        $model = new AnthropicModel('test', client: self::client($history), additionalConfig: [
            'params' => [
                'extra_headers' => ['Anthropic-Version' => '2023-06-01'],
                'extra_body' => ['temperature' => 0.1, 'top_k' => 3],
            ],
        ]);
        iterator_to_array($model->stream([Message::user('hi')]));

        self::assertCount(1, $history);
        self::assertSame('2023-06-01', $history[0]->getHeaderLine('anthropic-version'));
        $body = Json::decodeObject((string) $history[0]->getBody());
        self::assertSame(0.1, $body['temperature']);
        self::assertSame(3, $body['top_k']);
        self::assertArrayNotHasKey('extra_body', $body);
    }

    public function testDuplicateSamplingParametersFailEvenWithTheLegacyVersion(): void
    {
        $history = [];
        $model = new AnthropicModel('test', client: self::client($history), additionalConfig: [
            'anthropicVersion' => '2023-06-01',
            'params' => ['temperature' => 0, 'extra_body' => ['temperature' => 0]],
        ]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('both directly and in extra_body: temperature');
        iterator_to_array($model->stream([Message::user('hi')]));
    }

    public function testModernFormattingKeepsNestedDocumentsAndSendsScopedSystemBeta(): void
    {
        $history = [];
        $model = new AnthropicModel('test', 'claude-opus-5-5', self::client($history), ['betas' => ['another-beta']]);
        $document = new DocumentBlock('notes', 'txt', ['text' => 'notes to read']);
        iterator_to_array($model->stream([
            Message::assistant([$document, new TextBlock('answer')]),
            Message::user([new ToolResultBlock('result', 'success', [$document]), new InjectedBlock('temporary', 'test')]),
        ]));

        self::assertCount(1, $history);
        $request = $history[0];
        $body = Json::decodeObject((string) $request->getBody());
        self::assertSame('2026-10-21', $request->getHeaderLine('anthropic-version'));
        self::assertSame('another-beta,mid-conversation-system-clear-at-2026-08-21', $request->getHeaderLine('anthropic-beta'));
        self::assertSame([['type' => 'text', 'text' => 'answer']], $body['messages'][0]['content']);
        self::assertSame('document', $body['messages'][1]['content'][0]['content'][0]['type']);
        self::assertSame('next_user_message', $body['messages'][2]['clear_at']);
    }

    public function testLegacyClientHeaderAndBedrockBodyKeepTheirOwnVersion(): void
    {
        $history = [];
        $client = self::client($history, ['ANTHROPIC-VERSION' => '2023-06-01']);
        $messages = [Message::assistant(new DocumentBlock('notes', 'txt', ['text' => 'older document']))];
        $model = new AnthropicModel('test', client: $client, additionalConfig: ['topK' => 4]);
        iterator_to_array($model->stream($messages));
        self::assertCount(1, $history);
        $request = $history[0];
        self::assertSame('2023-06-01', $request->getHeaderLine('anthropic-version'));
        $body = Json::decodeObject((string) $request->getBody());
        self::assertSame(4, $body['top_k']);
        self::assertSame('document', $body['messages'][0]['content'][0]['type']);

        $history = [];
        $model = new AnthropicModel(
            modelId: 'global.anthropic.claude-opus-5-5',
            client: self::client($history),
            additionalConfig: ['params' => ['temperature' => 0.2]],
            bedrock: new BedrockInvokeModelConfig(region: 'us-east-1', accessKeyId: 'test', secretAccessKey: 'test-secret'),
        );
        iterator_to_array($model->stream($messages));
        self::assertCount(1, $history);
        $body = Json::decodeObject((string) $history[0]->getBody());
        self::assertSame('bedrock-2023-05-31', $body['anthropic_version']);
        self::assertSame(0.2, $body['temperature']);
        self::assertSame('document', $body['messages'][0]['content'][0]['type']);
    }

    /**
     * @param list<RequestInterface> $history
     * @param array<string, string> $headers
     */
    private static function client(array &$history, array $headers = []): Client
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], Json::encode([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'stop_reason' => 'end_turn',
        ]))]));
        $stack->push(Middleware::tap(static function (RequestInterface $request) use (&$history): void {
            $history[] = $request;
        }));

        return new Client(['handler' => $stack, 'headers' => $headers]);
    }
}
