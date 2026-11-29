<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\ByteStream\StreamException;
use Amp\Http\Client\TimeoutException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\CancellationToken;
use Strands\Agent\StateStore;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Session\SnapshotSessionManager;
use Strands\Storage\InMemoryStorage;
use Strands\Support\Base64;
use Strands\Support\Json;
use Strands\Support\Mime;
use Strands\Tools\ToolContext;
use Strands\VendedTools\BashTool;
use Strands\VendedTools\FileEditorTool;
use Strands\VendedTools\HttpRequestTool;
use Strands\VendedTools\NotebookTool;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class VendedToolsMimeParityTest extends TestCase
{
    public function testMimeAndBase64Helpers(): void
    {
        self::assertSame('image/png', Mime::toMimeType('png'));
        self::assertSame('jpeg', Mime::toMediaFormat('image/jpeg'));
        self::assertSame('hello', Base64::decode(Base64::encode('hello')));
    }

    public function testHttpRequestToolReturnsResponseData(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(201, ['X-Test' => 'yes'], 'created'),
        ]))]);
        $tool = new HttpRequestTool($client);
        $result = $this->runTool($tool, ['url' => 'https://example.test', 'method' => 'POST', 'body' => ['ok' => true]]);
        $block = $result->content[0];

        self::assertSame('success', $result->status);
        self::assertInstanceOf(JsonBlock::class, $block);
        self::assertSame(201, $block->json['status']);
        self::assertSame('created', $block->json['body']);
    }

    public function testHttpRequestPreservesClientAuthorityAndCapsModelTimeout(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(201, ['X-Foo' => 'yes', 'Set-Cookie' => ['a=1', 'b=2'], 'Content-Type' => 'text/plain; charset=utf-8'], "✓\xFF"),
            new Response(410, [], 'secret response data'),
        ]));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'timeout' => 1.25, 'read_timeout' => 0.75, 'headers' => ['x-client' => 'configured']]);
        $tool = new HttpRequestTool($client, name: 'lookup');
        self::assertSame(['method', 'url'], $tool->spec()->inputSchema['required']);
        $result = $this->runTool($tool, [
            'method' => 'POST', 'url' => 'https://example.test', 'timeout' => 8,
            'headers' => ['content-type' => 'text/plain'], 'body' => 'query',
        ]);
        self::assertSame('success', $result->status);
        $output = $result->content[0];
        self::assertInstanceOf(JsonBlock::class, $output);
        self::assertSame('Created', $output->json['statusText']);
        self::assertSame('yes', $output->json['headers']['x-foo']);
        self::assertSame("a=1\nb=2", $output->json['headers']['set-cookie']);
        self::assertSame('✓�', $output->json['body']);
        $request = $history[0]['request'];
        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertSame('configured', $request->getHeaderLine('x-client'));
        self::assertSame('query', (string) $request->getBody());
        self::assertSame(1.25, $history[0]['options']['timeout']);
        self::assertSame(0.75, $history[0]['options']['read_timeout']);

        $err = $this->runTool($tool, ['method' => 'GET', 'url' => 'https://example.test/gone', 'timeout' => 0.5]);
        self::assertSame('error', $err->status);
        self::assertInstanceOf(TextBlock::class, $err->content[0]);
        self::assertSame('HTTP 410 Gone: GET https://example.test/gone', $err->content[0]->text);
        self::assertSame(0.5, $history[1]['options']['timeout']);
        self::assertSame('error', $this->runTool($tool, ['url' => 'file:///tmp/not-http', 'method' => 'GET'])->status);
        self::assertSame('error', $this->runTool($tool, ['url' => 'https://example.test', 'method' => 'GET', 'timeout' => 0])->status);
        self::assertSame('error', $this->runTool($tool, ['url' => 'https://example.test', 'method' => 'CONNECT'])->status);
    }

    public function testHttpRequestCancellationClosesTheResponseBody(): void
    {
        $signal = new CancellationToken();
        $source = Utils::streamFor('partial');
        $closed = false;
        $body = FnStream::decorate($source, [
            'read' => static function (int $length) use ($signal, $source): string {
                $signal->cancel();

                return $source->read($length);
            },
            'close' => static function () use (&$closed, $source): void {
                $closed = true;
                $source->close();
            },
        ]);
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $body)]))]);
        $tool = new HttpRequestTool($client);
        $result = $this->runTool($tool, ['url' => 'https://example.test', 'method' => 'GET'], cancellation: $signal);
        self::assertSame('error', $result->status);
        self::assertInstanceOf(TextBlock::class, $result->content[0]);
        self::assertSame('Request cancelled.', $result->content[0]->text);
        self::assertTrue($closed);
    }

    public function testHttpRequestReportsAnIncompleteBodyCausedByATransferTimeout(): void
    {
        $body = FnStream::decorate(Utils::streamFor('partial'), [
            'read' => static function (): never {
                throw new StreamException('Incomplete response.', 0, new TimeoutException('Transfer timed out.'));
            },
        ]);
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $body)]))]);
        $result = $this->runTool(new HttpRequestTool($client), ['url' => 'https://example.test', 'method' => 'GET']);

        self::assertSame('error', $result->status);
        self::assertInstanceOf(TextBlock::class, $result->content[0]);
        self::assertSame('Request timed out: Incomplete response.', $result->content[0]->text);
    }

    public function testNotebookToolUsesAgentState(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')])));
        $tool = new NotebookTool();
        $this->runTool($tool, ['action' => 'write', 'key' => 'note', 'value' => 'remember'], $agent);
        $result = $this->runTool($tool, ['action' => 'read', 'key' => 'note'], $agent);

        self::assertInstanceOf(JsonBlock::class, $result->content[0]);
        self::assertSame('remember', $result->content[0]->json);
    }

    public function testTextNotebookAppendsReplacesInsertsAndRestoresState(): void
    {
        $notebook = new NotebookTool(name: 'scratchpad');
        $storage = new InMemoryStorage();
        $model = new AgenticScriptedModel([
            Events::toolUse('scratchpad', 'create', '{"mode":"create","name":"notes","new_str":"alpha\nalpha"}'),
            Events::toolUse('scratchpad', 'append', '{"mode":"write","name":"notes","new_str":"omega"}'),
            Events::toolUse('scratchpad', 'replace', '{"mode":"write","name":"notes","old_str":"alpha","new_str":"first"}'),
            Events::toolUse('scratchpad', 'insert', '{"mode":"write","name":"notes","insertLine":-2,"newStr":"middle"}'),
            Events::toolUse('scratchpad', 'range', '{"mode":"read","name":"notes","read_range":[-2,-1]}'),
            Events::text('saved'),
        ]);
        $agent = new Agent(new AgentConfig($model, tools: [$notebook], sessionManager: new SnapshotSessionManager('notes', $storage)));
        self::assertSame(['mode'], $notebook->spec()->inputSchema['required']);
        self::assertSame('saved', $agent->invoke('Save notes')->text());
        $text = "first\nalpha\nmiddle\nomega";
        self::assertSame(['default' => '', 'notes' => $text], $agent->appState->get('notebooks'));
        self::assertStringContainsString('3: middle\\n4: omega', Json::encode($agent->messages()));

        $restored = new Agent(new AgentConfig(
            new ScriptedModel([]),
            tools: [$notebook],
            sessionManager: new SnapshotSessionManager('notes', $storage),
        ));
        self::assertSame($text, $restored->callTool('scratchpad', ['mode' => 'read', 'name' => 'notes']));
        self::assertSame("Cleared notebook 'notes'", $restored->callTool('scratchpad', ['mode' => 'clear', 'name' => 'notes']));
        self::assertSame("Available notebooks:\n- default: Empty\n- notes: Empty", $restored->callTool('scratchpad', ['mode' => 'list']));
    }

    public function testTextNotebookReadsLegacyTextAndRejectsInvalidWritesBeforeStoring(): void
    {
        $tool = new NotebookTool(maxNotebookSizeBytes: 5);
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), appState: ['notebook' => ['old' => 'cat', 'data' => [1]]]));
        $read = $this->runTool($tool, ['mode' => 'read', 'name' => 'old'], $agent);
        self::assertInstanceOf(TextBlock::class, $read->content[0]);
        self::assertSame('cat', $read->content[0]->text);
        self::assertFalse($agent->appState->has('notebooks'));
        $tooLarge = $this->runTool($tool, ['mode' => 'write', 'name' => 'old', 'new_str' => 'é'], $agent);
        $ambiguous = $this->runTool($tool, ['mode' => 'write', 'name' => 'old', 'new_str' => 'a', 'old_str' => 'a', 'insert_line' => 'a'], $agent);
        $badRange = $this->runTool($tool, ['mode' => 'read', 'name' => 'old', 'read_range' => [1, '2']], $agent);
        self::assertSame(['error', 'error', 'error'], [$tooLarge->status, $ambiguous->status, $badRange->status]);
        self::assertFalse($agent->appState->has('notebooks'));
        self::assertInstanceOf(TextBlock::class, $tooLarge->content[0]);
        self::assertStringContainsString('6 bytes', $tooLarge->content[0]->text);

        $this->expectException(\InvalidArgumentException::class);
        new NotebookTool(maxNotebookSizeBytes: 0);
    }

    public function testFileEditorToolEditsUnderRoot(): void
    {
        $root = sys_get_temp_dir() . '/strands-file-editor-' . bin2hex(random_bytes(4));
        mkdir($root);
        $tool = new FileEditorTool($root);
        $this->runTool($tool, ['action' => 'create', 'path' => 'a.txt', 'content' => 'one']);
        $this->runTool($tool, ['action' => 'insert', 'path' => 'a.txt', 'line' => 2, 'content' => 'two']);
        $result = $this->runTool($tool, ['action' => 'view', 'path' => 'a.txt']);

        self::assertInstanceOf(TextBlock::class, $result->content[0]);
        self::assertStringContainsString('one', $result->content[0]->text);
        self::assertStringContainsString('two', $result->content[0]->text);
    }

    public function testBashToolRunsAllowedCommand(): void
    {
        $tool = new BashTool(['printf']);
        $result = $this->runTool($tool, ['command' => 'printf hello']);

        self::assertSame('success', $result->status);
        self::assertInstanceOf(TextBlock::class, $result->content[0]);
        self::assertSame('hello', $result->content[0]->text);
    }

    /** @param array<string, mixed> $input */
    private function runTool(
        \Strands\Tools\Tool $tool,
        array $input,
        ?Agent $agent = null,
        ?CancellationToken $cancellation = null,
    ): \Strands\Messages\ToolResultBlock {
        $agent ??= new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')])));
        $generator = $tool->stream(new ToolContext(new ToolUseBlock($tool->name(), 'tool-1', $input), $agent, new StateStore(), $cancellation));
        iterator_to_array($generator, false);

        return $generator->getReturn();
    }
}
