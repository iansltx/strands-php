<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Sandbox\Sandbox;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\VendedTools\Edit;
use Strands\VendedTools\Read;
use Strands\VendedTools\Write;

final class CurrentFileToolsTest extends TestCase
{
    public function testReadPagesLinesThroughTheAgentSandbox(): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $sandbox->expects(self::exactly(2))->method('readText')->with('/remote/file.txt')->willReturn("one\n\ttwo\nthree\n");
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), sandbox: $sandbox, tools: [Read::create()]));
        self::assertSame(
            "     2\t\ttwo\n[Showing lines 2-2 of 4. Use offset/limit to read more.]",
            $agent->callTool('read', ['path' => '/remote/file.txt', 'offset' => 2, 'limit' => 1]),
        );
        self::assertSame(
            '[File has 4 lines; offset 5 is past the end.]',
            $agent->callTool('read', ['path' => '/remote/file.txt', 'offset' => 5]),
        );
    }

    public function testMediaUsesFileSignaturesAndRespectsOutputLimits(): void
    {
        $sandbox = $this->createStub(Sandbox::class);
        $sandbox->method('readFile')->willReturnMap([
            ['C:\\remote\\photo.png', "\xff\xd8\xff" . 'jpg-filename-mismatch'],
            ['/remote/my_ report.pdf', '%PDF-1.5'],
            ['/remote/not.png', 'not an image'],
        ]);
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), tools: [
            Read::create(sandbox: $sandbox),
            Read::create(media: false, sandbox: $sandbox, name: 'text_read'),
            Read::create(sandbox: $sandbox, name: 'bounded_read', maxMediaBytes: 4),
        ]));
        $image = $agent->callTool('read', ['path' => 'C:\\remote\\photo.png']);
        self::assertInstanceOf(ImageBlock::class, $image);
        self::assertSame('jpeg', $image->format);
        $document = $agent->callTool('read', ['path' => '/remote/my_ report.pdf']);
        self::assertInstanceOf(DocumentBlock::class, $document);
        self::assertSame('my report pdf', $document->name);
        self::assertStringContainsString(
            'This model cannot view document files.',
            $agent->callTool('text_read', ['path' => '/remote/my_ report.pdf']),
        );
        self::assertSame('error', $agent->callToolResult('read', ['path' => '/remote/not.png'])->status);
        self::assertSame('error', $agent->callToolResult('bounded_read', ['path' => '/remote/my_ report.pdf'])->status);
    }

    public function testWriteAndEditPreserveExactTextAndRejectAmbiguousMatches(): void
    {
        $path = '/remote/code.php';
        $sandbox = $this->createMock(Sandbox::class);
        $written = [];
        $sandbox->expects(self::exactly(2))->method('writeText')->willReturnCallback(
            static function (string $path, string $content) use (&$written): void {
                $written[] = [$path, $content];
            },
        );
        $sandbox->method('readText')->willReturnOnConsecutiveCalls("literal\ttext\n", 'duplicate duplicate');
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), tools: [
            Write::create($sandbox), Edit::create($sandbox),
        ]));

        self::assertSame('Wrote 2 lines to /remote/code.php.', $agent->callTool('write', ['path' => $path, 'content' => "literal\ttext\n"]));
        self::assertSame('Edited /remote/code.php.', $agent->callTool('edit', [
            'path' => $path, 'old_str' => "\ttext", 'new_str' => "\tupdated",
        ]));
        self::assertSame([[$path, "literal\ttext\n"], [$path, "literal\tupdated\n"]], $written);
        self::assertSame('error', $agent->callToolResult('edit', [
            'path' => $path, 'old_str' => 'duplicate', 'new_str' => 'change',
        ])->status);
    }

    public function testInvalidInputsFailBeforeSandboxAccess(): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects(self::never())->method('readText');
        $sandbox->expects(self::never())->method('writeText');
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), tools: [
            Read::create(sandbox: $sandbox), Write::create($sandbox), Edit::create($sandbox),
        ]));
        self::assertSame('error', $agent->callToolResult('read', ['path' => '/file.txt', 'offset' => 0])->status);
        self::assertSame('error', $agent->callToolResult('read', ['path' => 'relative.txt'])->status);
        self::assertSame('error', $agent->callToolResult('write', ['path' => '/dir/../file', 'content' => 'data'])->status);
        self::assertSame('error', $agent->callToolResult('edit', ['path' => '/file', 'old_str' => '', 'new_str' => 'data'])->status);
    }
}
