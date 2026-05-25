<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Base64;
use Strands\Support\Mime;
use Strands\Tools\ToolContext;
use Strands\VendedTools\BashTool;
use Strands\VendedTools\FileEditorTool;
use Strands\VendedTools\HttpRequestTool;
use Strands\VendedTools\NotebookTool;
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

    public function testNotebookToolUsesAgentState(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')])));
        $tool = new NotebookTool();
        $this->runTool($tool, ['action' => 'write', 'key' => 'note', 'value' => 'remember'], $agent);
        $result = $this->runTool($tool, ['action' => 'read', 'key' => 'note'], $agent);

        self::assertInstanceOf(JsonBlock::class, $result->content[0]);
        self::assertSame('remember', $result->content[0]->json);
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
    private function runTool(\Strands\Tools\Tool $tool, array $input, ?Agent $agent = null): \Strands\Messages\ToolResultBlock
    {
        $agent ??= new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')])));
        $generator = $tool->stream(new ToolContext(new ToolUseBlock($tool->name(), 'tool-1', $input), $agent, new StateStore()));
        iterator_to_array($generator, false);

        return $generator->getReturn();
    }
}
