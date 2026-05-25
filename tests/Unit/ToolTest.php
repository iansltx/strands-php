<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolName;
use Strands\Tools\ToolRegistry;
use Strands\Tools\ToolStreamEvent;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class ToolTest extends TestCase
{
    public function testFunctionToolReturnsTextForScalarResult(): void
    {
        $tool = new FunctionTool(
            "echo",
            "Echoes input.",
            ["type" => "object"],
            static fn(array $input): string => $input["value"],
        );
        $result = $this->runTool($tool, ["value" => "hello"]);

        self::assertSame("success", $result->status);
        $block = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $block);
        self::assertSame("hello", $block->text);
    }

    public function testFunctionToolReturnsJsonForArrayResult(): void
    {
        $tool = new FunctionTool(
            "data",
            "Returns data.",
            ["type" => "object"],
            static fn(): array => ["ok" => true],
        );
        $result = $this->runTool($tool, []);

        $block = $result->content[0];
        self::assertInstanceOf(JsonBlock::class, $block);
        self::assertSame(["ok" => true], $block->json);
    }

    public function testFunctionToolValidatesRequiredInput(): void
    {
        $tool = new FunctionTool(
            "calc",
            "Adds.",
            [
                "type" => "object",
                "required" => ["a"],
                "properties" => ["a" => ["type" => "number"]],
            ],
            static fn(): string => "unreachable",
        );
        $result = $this->runTool($tool, []);

        self::assertSame("error", $result->status);
        $block = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $block);
        self::assertStringContainsString(
            "Missing required property",
            $block->text,
        );
    }

    public function testFunctionToolCapturesThrownErrors(): void
    {
        $tool = new FunctionTool(
            "boom",
            "Fails.",
            ["type" => "object"],
            static function (): never {
                throw new \RuntimeException("bad");
            },
        );
        $result = $this->runTool($tool, []);

        self::assertSame("error", $result->status);
        $block = $result->content[0];
        self::assertInstanceOf(TextBlock::class, $block);
        self::assertStringContainsString("bad", $block->text);
        self::assertInstanceOf(\RuntimeException::class, $result->error);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFunctionToolPassesThroughStreamEvents(): void
    {
        ini_set("memory_limit", "1024M");

        $tool = new FunctionTool(
            "streamer",
            "Streams.",
            ["type" => "object"],
            static function (): \Generator {
                yield new ToolStreamEvent(["step" => 1]);
                return "done";
            },
        );
        $agent = new Agent(
            new AgentConfig(new ScriptedModel([Events::text("ok")])),
        );
        $generator = $tool->stream(
            new ToolContext(
                new ToolUseBlock("streamer", "t1", []),
                $agent,
                new StateStore(),
            ),
        );
        $events = iterator_to_array($generator, false);

        self::assertCount(1, $events);
        $block = $generator->getReturn()->content[0];
        self::assertInstanceOf(TextBlock::class, $block);
        self::assertSame("done", $block->text);
    }

    public function testToolRegistryReplacesToolsByName(): void
    {
        $first = new FunctionTool(
            "same",
            "First.",
            ["type" => "object"],
            static fn(): string => "1",
        );
        $second = new FunctionTool(
            "same",
            "Second.",
            ["type" => "object"],
            static fn(): string => "2",
        );
        $registry = new ToolRegistry([$first]);
        $registry->add($second);

        self::assertSame($second, $registry->get("same"));
        self::assertCount(1, $registry->all());
        self::assertSame("same", $registry->specs()[0]->name);
    }

    public function testInvalidToolNameFails(): void
    {
        self::assertFalse(ToolName::isValid("bad name"));
        $this->expectException(\InvalidArgumentException::class);
        new FunctionTool(
            "bad name",
            "Invalid.",
            ["type" => "object"],
            static fn(): string => "x",
        );
    }

    /** @param array<string, mixed> $input */
    private function runTool(
        FunctionTool $tool,
        array $input,
    ): \Strands\Messages\ToolResultBlock {
        $agent = new Agent(
            new AgentConfig(new ScriptedModel([Events::text("ok")])),
        );
        $generator = $tool->stream(
            new ToolContext(
                new ToolUseBlock($tool->name(), "tool-1", $input),
                $agent,
                new StateStore(),
            ),
        );
        iterator_to_array($generator, false);

        return $generator->getReturn();
    }
}
