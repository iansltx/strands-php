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
use Strands\Exceptions\ModelException;
use Strands\Messages\CachePointBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\BedrockModel;
use Strands\Models\CacheConfig;
use Strands\Models\StreamOptions;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

final class CurrentBedrockCachePointsTest extends TestCase
{
    private const array POINT = ['cachePoint' => ['type' => 'default']];

    public function testNovaUsesRecentTextBoundariesAndKeepsTheToolLoopPrefix(): void
    {
        $model = self::model('global.amazon.nova-2-lite-v1:0', 'us-east-1');
        $image = new ImageBlock('png', ['bytes' => 'png']);
        $messages = [
            Message::user('oldest'), Message::assistant('zero'),
            Message::user('first'), Message::assistant('one'),
            Message::user('second'), Message::assistant('two'),
            Message::user([new TextBlock('third'), $image, new TextBlock('per call')]),
        ];
        $options = new StreamOptions(
            systemPrompt: [new TextBlock('system'), new CachePointBlock(ttl: '1h')],
            toolSpecs: [new ToolSpec('lookup', 'Lookup')],
            dynamicTrailingBlocks: 1,
        );

        $body = $model->formatRequest($messages, $options);

        self::assertSame('cachePoints', $model->modelInfo()->capabilities->promptCaching);
        self::assertSame([['text' => 'system'], self::POINT], $body['system']);
        self::assertCount(1, $body['toolConfig']['tools']);
        self::assertSame([['text' => 'oldest']], $body['messages'][0]['content']);
        self::assertSame(self::POINT, $body['messages'][2]['content'][1]);
        self::assertSame(self::POINT, $body['messages'][4]['content'][1]);
        self::assertSame(self::POINT, $body['messages'][6]['content'][1]);
        self::assertArrayHasKey('image', $body['messages'][6]['content'][2]);
        self::assertSame(['text' => 'per call'], $body['messages'][6]['content'][3]);

        $loop = $model->formatRequest([
            ...array_slice($messages, 0, 6),
            Message::user([new TextBlock('third'), $image]),
            Message::assistant(new ToolUseBlock('lookup', 'call', [])),
            Message::user(new ToolResultBlock('call', 'success', [new TextBlock('result')])),
        ], new StreamOptions(systemPrompt: 'system', toolSpecs: [new ToolSpec('lookup', 'Lookup')]));

        foreach ([2, 4, 6] as $index) {
            self::assertSame(self::POINT, $loop['messages'][$index]['content'][1]);
        }
        self::assertCount(1, $loop['messages'][8]['content']);
        self::assertArrayHasKey('toolResult', $loop['messages'][8]['content'][0]);
    }

    public function testRestrictedMessagesReserveRoomForSystemPoints(): void
    {
        $model = self::model('amazon.nova-lite-v1:0', 'us-east-1');
        $messages = [
            Message::user('first'), Message::assistant('one'),
            Message::user('second'), Message::assistant('two'),
            Message::user([new TextBlock('prefix'), new CachePointBlock(ttl: '1h'), new TextBlock('fresh')]),
        ];
        $body = $model->formatRequest($messages, new StreamOptions(systemPrompt: [
            new TextBlock('system'), new CachePointBlock(), new TextBlock('more system'), new CachePointBlock(),
        ]));

        self::assertSame([['text' => 'first']], $body['messages'][0]['content']);
        self::assertSame(self::POINT, $body['messages'][2]['content'][1]);
        self::assertSame([['text' => 'prefix'], self::POINT, ['text' => 'fresh']], $body['messages'][4]['content']);
    }

    public function testGptCacheRefusalRetriesAndRemembersOnlyTheAffectedModelAndRegion(): void
    {
        $history = [];
        $model = self::model('openai.gpt-5.6', 'us-west-9', self::client($history, self::cacheRefusal(), self::success(), self::success()));
        $messages = [Message::user([new TextBlock('message'), new CachePointBlock(ttl: '1h')])];
        $options = new StreamOptions(
            systemPrompt: [new TextBlock('system'), new CachePointBlock(ttl: '1h')],
            toolSpecs: [new ToolSpec('lookup', 'Lookup')],
        );
        self::assertSame('cachePoints', $model->modelInfo()->capabilities->promptCaching);

        iterator_to_array($model->stream($messages, $options), false);
        iterator_to_array($model->stream($messages, $options), false);

        self::assertCount(3, $history);
        $first = self::body($history[0]);
        self::assertSame(self::POINT, $first['system'][1]);
        self::assertSame(self::POINT, $first['messages'][0]['content'][1]);
        self::assertCount(1, $first['toolConfig']['tools']);
        $resent = self::body($history[1]);
        self::assertSame([['text' => 'system']], $resent['system']);
        self::assertSame([['text' => 'message']], $resent['messages'][0]['content']);
        self::assertSame($resent, self::body($history[2]));
        self::assertSame('auto', $model->modelInfo()->capabilities->promptCaching);
        self::assertSame('auto', self::model('openai.gpt-5.6', 'us-west-9')->modelInfo()->capabilities->promptCaching);
        self::assertSame('cachePoints', self::model('openai.gpt-5.6', 'us-west-8')->modelInfo()->capabilities->promptCaching);
    }

    public function testARejectedResendDoesNotRememberARefusal(): void
    {
        $history = [];
        $model = self::model('openai.gpt-5.6', 'us-west-7', self::client(
            $history,
            self::cacheRefusal(),
            new Response(403, ['x-amzn-errortype' => 'AccessDeniedException'], '{"message":"Access denied for this account"}'),
            self::success(),
        ));
        $messages = [Message::user('task')];
        try {
            iterator_to_array($model->stream($messages), false);
            self::fail('Expected the resend to be denied.');
        } catch (ModelException) {
            self::assertSame('cachePoints', $model->modelInfo()->capabilities->promptCaching);
        }

        iterator_to_array($model->stream($messages), false);

        self::assertCount(3, $history);
        self::assertSame([['text' => 'task']], self::body($history[1])['messages'][0]['content']);
        self::assertSame(self::POINT, self::body($history[2])['messages'][0]['content'][1]);
    }

    private static function model(string $modelId, string $region, ?Client $client = null): BedrockModel
    {
        return new BedrockModel(
            $modelId,
            region: $region,
            accessKeyId: 'test',
            secretAccessKey: 'test-secret',
            client: $client,
            additionalConfig: ['cacheConfig' => new CacheConfig(ttl: '1h', toolsTtl: true)],
        );
    }

    private static function cacheRefusal(): Response
    {
        return new Response(403, [], '{"__type":"aws.bedrock#AccessDeniedException","message":"This model did not allow prompt caching"}');
    }

    private static function success(): Response
    {
        return new Response(200, [], '{"output":{"message":{"content":[{"text":"ok"}]}},"stopReason":"end_turn"}');
    }

    /** @param array<int, array<string, mixed>> $history */
    private static function client(array &$history, Response ...$responses): Client
    {
        $stack = HandlerStack::create(new MockHandler(array_values($responses)));
        $stack->push(Middleware::tap(static function (RequestInterface $request) use (&$history): void {
            $history[] = ['request' => $request];
        }));

        return new Client(['handler' => $stack]);
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private static function body(array $entry): array
    {
        self::assertInstanceOf(RequestInterface::class, $entry['request']);

        return Json::decodeObject((string) $entry['request']->getBody());
    }
}
