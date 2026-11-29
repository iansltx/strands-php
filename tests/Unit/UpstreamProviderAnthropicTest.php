<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Messages\CachePointBlock;
use Strands\Messages\CitationsBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\TextBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\CacheConfig;
use Strands\Models\StreamOptions;
use Strands\Support\Json;
use Strands\Tools\ToolChoice;
use Strands\Tools\ToolSpec;

final class UpstreamProviderAnthropicTest extends TestCase
{
    public function testThinkingRedactedBlocksAndCachedTokensAreAggregated(): void
    {
        $history = [];
        $model = $this->model($history, ['content' => [
            ['type' => 'thinking', 'thinking' => 'Thinking', 'signature' => 'sig'],
            ['type' => 'redacted_thinking', 'data' => 'redacted'],
            ['type' => 'server_tool_use', 'name' => 'web_search'],
            ['type' => 'text', 'text' => 'Answer'],
        ], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'cache_read_input_tokens' => 80,
            'cache_creation_input_tokens' => 20]]);
        $stream = $model->streamAggregated([]);
        iterator_to_array($stream);
        $result = $stream->getReturn();
        self::assertSame('Answer', $result->message->text());
        self::assertCount(3, $result->message->content);
        self::assertInstanceOf(ReasoningBlock::class, $result->message->content[0]);
        self::assertSame('sig', $result->message->content[0]->signature);
        self::assertInstanceOf(ReasoningBlock::class, $result->message->content[1]);
        self::assertSame('redacted', $result->message->content[1]->redactedContent);
        // Upstream keeps Anthropic's input_tokens bare (it excludes the cache counters)
        // and reports the four-counter sum as the total.
        self::assertSame(10, $result->metadata?->usage?->inputTokens);
        self::assertSame(80, $result->metadata->usage->cacheReadInputTokens);
        self::assertSame(20, $result->metadata->usage->cacheWriteInputTokens);
        self::assertSame(115, $result->metadata->usage->totalTokens());
    }

    public function testStreamingThinkingSignaturesSkipServerBlocksAndCountCachedInput(): void
    {
        $history = [];
        $events = [
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 2, 'cache_read_input_tokens' => 3]]],
            ['type' => 'content_block_start', 'content_block' => ['type' => 'server_tool_use', 'name' => 'web_search']],
            ['type' => 'content_block_delta', 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{}']],
            ['type' => 'content_block_stop'],
            ['type' => 'content_block_start', 'content_block' => ['type' => 'thinking']],
            ['type' => 'content_block_delta', 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Thinking']],
            ['type' => 'content_block_delta', 'delta' => ['type' => 'signature_delta', 'signature' => 'sig']],
            ['type' => 'content_block_stop'],
            ['type' => 'message_delta', 'usage' => ['output_tokens' => 4]],
        ];
        $model = $this->model($history, $events, sse: true);
        $stream = $model->streamAggregated([]);
        iterator_to_array($stream);
        $result = $stream->getReturn();
        self::assertCount(1, $result->message->content);
        self::assertInstanceOf(ReasoningBlock::class, $result->message->content[0]);
        self::assertSame('Thinking', $result->message->content[0]->text);
        self::assertSame('sig', $result->message->content[0]->signature);
        self::assertSame(9, $result->metadata?->usage?->totalTokens());
    }

    public function testCitationsStreamIntoTheTextBlockAndReplayAsText(): void
    {
        $history = [];
        $events = [
            ["type" => "content_block_start", "content_block" => ["type" => "text", "text" => ""]],
            ["type" => "content_block_delta", "delta" => ["type" => "text_delta", "text" => "Answer"]],
            ["type" => "content_block_delta", "delta" => ["type" => "citations_delta", "citation" => [
                "type" => "char_location",
                "document_title" => "Guide",
                "cited_text" => "quoted",
                "document_index" => 2,
                "start_char_index" => 4,
                "end_char_index" => 9,
            ]]],
            ["type" => "content_block_delta", "delta" => ["type" => "citations_delta", "citation" => [
                "type" => "web_search_result_location",
                "url" => "https://example.test/a",
                "title" => "Example",
            ]]],
            ["type" => "content_block_delta", "delta" => ["type" => "citations_delta", "citation" => [
                "type" => "unknown_location",
            ]]],
            ["type" => "content_block_stop"],
            ["type" => "message_delta", "delta" => ["stop_reason" => "end_turn"]],
            ["type" => "message_stop"],
        ];
        $model = $this->model($history, $events, sse: true);
        $stream = $model->streamAggregated([]);
        iterator_to_array($stream, false);
        $block = $stream->getReturn()->message->content[0];

        self::assertInstanceOf(CitationsBlock::class, $block);
        self::assertSame("Answer", $stream->getReturn()->message->text());
        self::assertCount(2, $block->citations);
        self::assertSame("Guide", $block->citations[0]["title"]);
        self::assertSame(
            ["documentChar" => ["documentIndex" => 2, "start" => 4, "end" => 9]],
            $block->citations[0]["location"],
        );
        self::assertSame([["text" => "quoted"]], $block->citations[0]["sourceContent"]);
        self::assertSame(
            ["web" => ["url" => "https://example.test/a", "domain" => "example.test"]],
            $block->citations[1]["location"],
        );

        $replay = [];
        iterator_to_array($this->model($replay, ["content" => []])->stream([
            Message::assistant($block),
        ]));
        self::assertSame(
            [["type" => "text", "text" => "Answer"]],
            $this->body($replay)["messages"][0]["content"],
        );
    }

    public function testNonStreamingTextCitationsAreAggregated(): void
    {
        $history = [];
        $model = $this->model($history, ["content" => [[
            "type" => "text",
            "text" => "Answer",
            "citations" => [[
                "type" => "page_location",
                "document_index" => 0,
                "start_page_number" => 3,
                "end_page_number" => 4,
                "title" => "Manual",
            ]],
        ]], "stop_reason" => "end_turn"]);
        $stream = $model->streamAggregated([]);
        iterator_to_array($stream, false);
        $block = $stream->getReturn()->message->content[0];

        self::assertInstanceOf(CitationsBlock::class, $block);
        self::assertSame("Answer", $stream->getReturn()->message->text());
        self::assertSame(
            ["documentPage" => ["documentIndex" => 0, "start" => 3, "end" => 4]],
            $block->citations[0]["location"],
        );
    }

    public function testNativeToolsAppendWithoutClobberingFunctionToolsOrConfiguration(): void
    {
        $history = [];
        $config = ['anthropicTools' => [['type' => 'web_search_20250305', 'name' => 'web_search']],
            'params' => ['tools' => [['type' => 'web_fetch_20250910', 'name' => 'web_fetch']]],
            'cacheConfig' => new CacheConfig(ttl: '1h', toolsTtl: true)];
        $model = $this->model($history, ['content' => []], $config);
        iterator_to_array($model->stream([], new StreamOptions(toolSpecs: [new ToolSpec('lookup', 'Look up.')])));
        $body = $this->body($history);
        self::assertSame(['lookup', 'web_search', 'web_fetch'], array_column($body['tools'], 'name'));
        self::assertArrayNotHasKey('cache_control', $body['tools'][0]);
        self::assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $body['tools'][2]['cache_control']);
        self::assertSame($config['params'], $model->getConfig()['params']);
    }

    public function testForcedToolChoiceSuppressesServerTools(): void
    {
        $history = [];
        $model = $this->model($history, ['content' => []], ['anthropic_tools' => [['type' => 'web_search_20250305', 'name' => 'web_search']]]);
        iterator_to_array($model->stream([], new StreamOptions(
            toolSpecs: [new ToolSpec('lookup', 'Look up.')],
            toolChoice: ToolChoice::tool('lookup')
        )));
        self::assertSame(['lookup'], array_column($this->body($history)['tools'], 'name'));
    }

    public function testRequestsPreserveUrlImagesNativeTextDocumentsAndReasoning(): void
    {
        $this->expectErrorLog();
        $history = [];
        $model = $this->model($history, ['content' => []]);
        iterator_to_array($model->stream([Message::user([
            new ImageBlock('webp', ['url' => 'https://example.test/image.webp']),
            new DocumentBlock('note', 'txt', ['bytes' => 'Hello']),
            new DocumentBlock('remote', 'pdf', ['location' => ['uri' => 's3://bucket/file']]),
        ]), Message::assistant(new ReasoningBlock('Thinking', 'sig'))]));
        $body = $this->body($history);
        self::assertSame(['type' => 'url', 'url' => 'https://example.test/image.webp'], $body['messages'][0]['content'][0]['source']);
        self::assertSame(['type' => 'text', 'media_type' => 'text/plain', 'data' => 'Hello'], $body['messages'][0]['content'][1]['source']);
        self::assertCount(2, $body['messages'][0]['content']);
        self::assertSame(['type' => 'thinking', 'thinking' => 'Thinking', 'signature' => 'sig'], $body['messages'][1]['content'][0]);
    }

    public function testCacheMarkersHonorBoundaryAndDynamicTailAndSystemDisable(): void
    {
        $history = [];
        $model = $this->model($history, ['content' => []], ['cacheConfig' => new CacheConfig(ttl: '1h', systemPromptTtl: false)]);
        iterator_to_array($model->stream([Message::user([new TextBlock('prefix'), new CachePointBlock(ttl: '5m'),
            new TextBlock('tail')])], new StreamOptions(systemPrompt: 'system')));
        $body = $this->body($history);
        self::assertSame(['type' => 'ephemeral', 'ttl' => '5m'], $body['messages'][0]['content'][0]['cache_control']);
        self::assertArrayNotHasKey('cache_control', $body['messages'][0]['content'][1]);
        self::assertArrayNotHasKey('cache_control', $body['system'][0]);
        $history = [];
        $model = $this->model($history, ['content' => []], ['cacheConfig' => new CacheConfig(ttl: '1h')]);
        iterator_to_array($model->stream(
            [Message::user([new TextBlock('prefix'), new TextBlock('dynamic')])],
            new StreamOptions(dynamicTrailingBlocks: 1)
        ));
        $body = $this->body($history);
        self::assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $body['messages'][0]['content'][0]['cache_control']);
        self::assertArrayNotHasKey('cache_control', $body['messages'][0]['content'][1]);
    }

    public function testUnsupportedImageFormatIsRejectedBeforeHttp(): void
    {
        $history = [];
        $this->expectException(\InvalidArgumentException::class);
        iterator_to_array($this->model($history, ['content' => []])->stream([Message::user(new ImageBlock('bmp', ['bytes' => 'x']))]));
    }

    public function testMessagesCacheOptOutKeepsTheSystemAndCallerPlacedMessagePoints(): void
    {
        $history = [];
        $model = $this->model($history, ['content' => []], ['cacheConfig' => new CacheConfig(messagesTtl: false)]);
        iterator_to_array($model->stream([
            Message::user([new TextBlock('manual'), new CachePointBlock(ttl: '1h')]),
            Message::assistant('answer'),
            Message::user('latest'),
        ], new StreamOptions(systemPrompt: 'system')));

        $body = $this->body($history);
        self::assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control']);
        self::assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $body['messages'][0]['content'][0]['cache_control']);
        self::assertArrayNotHasKey('cache_control', $body['messages'][2]['content'][0]);
    }

    public function testUnsupportedDocumentFormatIsRejectedBeforeHttp(): void
    {
        $history = [];
        $this->expectException(\InvalidArgumentException::class);
        iterator_to_array($this->model($history, ['content' => []])->stream([Message::user(new DocumentBlock('file', 'docx', ['bytes' => 'x']))]));
    }

    public function testInvalidUtf8TextDocumentsAreRejectedBeforeHttp(): void
    {
        $history = [];
        $this->expectException(\InvalidArgumentException::class);
        iterator_to_array($this->model($history, ['content' => []])->stream([Message::user(new DocumentBlock('file', 'txt', ['bytes' => "\xff"]))]));
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @param array<string, mixed>|list<array<string, mixed>> $payload
     * @param array<string, mixed> $config
     */
    private function model(array &$history, array $payload, array $config = [], bool $sse = false): AnthropicModel
    {
        $body = $sse ? implode('', array_map(static fn(array $event): string => 'data: ' . Json::encode($event) . "\n\n", $payload)) : Json::encode($payload);
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], $body)]));
        $stack->push(static function (callable $handler) use (&$history): callable {
            return static function (RequestInterface $request, array $options) use ($handler, &$history): PromiseInterface {
                $history[] = ['request' => $request];

                return $handler($request, $options);
            };
        });

        return new AnthropicModel('key', client: new Client(['handler' => $stack]), additionalConfig: $config);
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @return array<string, mixed>
     */
    private function body(array $history): array
    {
        return Json::decodeObject((string) $history[0]['request']->getBody());
    }
}
