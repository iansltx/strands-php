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
    private function runTool(\Strands\Tools\Tool $tool, array $input, ?Agent $agent = null): \Strands\Messages\ToolResultBlock
    {
        $agent ??= new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')])));
        $generator = $tool->stream(new ToolContext(new ToolUseBlock($tool->name(), 'tool-1', $input), $agent, new StateStore()));
        iterator_to_array($generator, false);

        return $generator->getReturn();
    }
}
