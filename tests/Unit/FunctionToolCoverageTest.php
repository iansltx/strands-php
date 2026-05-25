<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolStreamEvent;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class FunctionToolCoverageTest extends TestCase
{
    public function testFromCallableBuildsDescriptionAndSchemaFromMethodSignatures(): void
    {
        $fixture = new class {
            /**
             * Build a report.
             */
            public static function buildReport(
                string $name,
                ToolContext $context,
                ?int $count = null,
                int|float $ratio = 1,
            ): string {
                $context->invocationState->set("seen", $name);

                return sprintf(
                    "%s:%s:%s",
                    $name,
                    (string) $count,
                    (string) $ratio,
                );
            }
        };

        $tool = FunctionTool::fromCallable($fixture::class . "::buildReport");
        $spec = $tool->spec();

        self::assertSame("buildreport", $tool->name());
        self::assertSame("Build a report.", $tool->description());
        self::assertSame("buildreport", $spec->name);
        self::assertSame(["name"], $spec->inputSchema["required"]);
        self::assertSame(
            ["type" => "string"],
            $spec->inputSchema["properties"]["name"],
        );
        self::assertSame(
            ["type" => ["integer", "null"]],
            $spec->inputSchema["properties"]["count"],
        );
        self::assertSame(
            ["integer", "number"],
            $spec->inputSchema["properties"]["ratio"]["type"],
        );
        self::assertArrayNotHasKey("context", $spec->inputSchema["properties"]);

        $state = new StateStore();
        $result = $this->runTool(
            $tool,
            ["name" => "report", "count" => 2, "ratio" => 1.5],
            $state,
        );

        self::assertSame("success", $result->status);
        self::assertSame("report", $state->get("seen"));
        self::assertSame("report:2:1.5", $result->content[0]->text);
    }

    public function testFromCallableSupportsStringCallableAndInvokableObjects(): void
    {
        $trimTool = FunctionTool::fromCallable("trim");
        $trimmed = $this->runTool($trimTool, ["string" => "  hello  "]);
        self::assertSame("trim", $trimTool->name());
        self::assertSame("Invoke trim.", $trimTool->description());
        self::assertSame("hello", $trimmed->content[0]->text);

        $invokableTool = FunctionTool::fromCallable(
            new class {
                public function __invoke(string $value): string
                {
                    return strtoupper($value);
                }
            },
            "invokable_tool",
            "Invokes an object.",
        );
        $invoked = $this->runTool($invokableTool, ["value" => "hello"]);

        self::assertSame("invokable_tool", $invokableTool->name());
        self::assertSame("Invokes an object.", $invokableTool->description());
        self::assertSame("HELLO", $invoked->content[0]->text);
    }

    public function testNormalizeResultCoversNullListsAndObjects(): void
    {
        $tool = new FunctionTool(
            "normalize_result",
            "Normalizes results.",
            ["type" => "object"],
            static fn(): string => "unused",
        );

        self::assertInstanceOf(
            TextBlock::class,
            $tool->normalizeResult(new TextBlock("text"))[0],
        );
        $contentBlockList = $tool->normalizeResult([
            new TextBlock("one"),
            new JsonBlock(["ok" => true]),
        ]);
        self::assertCount(2, $contentBlockList);
        self::assertInstanceOf(TextBlock::class, $contentBlockList[0]);
        self::assertSame("one", $contentBlockList[0]->text);
        self::assertInstanceOf(JsonBlock::class, $contentBlockList[1]);
        self::assertSame(["ok" => true], $contentBlockList[1]->json);
        self::assertSame("", $tool->normalizeResult(null)[0]->text);
        self::assertSame([], $tool->normalizeResult([])[0]->json);
        self::assertSame(
            ["ok" => true],
            $tool->normalizeResult(["ok" => true])[0]->json,
        );
        self::assertSame("42", $tool->normalizeResult(42)[0]->text);
        self::assertEquals(
            (object) ["ok" => true],
            $tool->normalizeResult((object) ["ok" => true])[0]->json,
        );
    }

    public function testStreamPropagatesInterruptsAndRejectsInvalidHandlers(): void
    {
        try {
            new FunctionTool(
                "invalid_handler",
                "Invalid handler.",
                ["type" => "object"],
                "not-callable",
            );
            self::fail("Expected invalid handler to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "FunctionTool handler must be callable.",
                $exception->getMessage(),
            );
        }

        $tool = new FunctionTool(
            "interrupting_tool",
            "Interrupts execution.",
            ["type" => "object"],
            static function (): never {
                throw new InterruptException(
                    new Interrupt("interrupt-1", "approval"),
                );
            },
        );

        $this->expectException(InterruptException::class);
        $generator = $tool->stream($this->toolContext("interrupting_tool", []));
        iterator_to_array($generator, false);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStreamSupportsGeneratorReturnValuesFromCallableFactory(): void
    {
        ini_set("memory_limit", "1024M");

        $tool = FunctionTool::fromCallable(static function (
            string $value,
        ): \Generator {
            yield new ToolStreamEvent(["value" => $value]);
            return ["echo" => $value];
        }, "generator_tool");

        $generator = $tool->stream(
            $this->toolContext("generator_tool", [
                "value" => "hello",
            ]),
        );
        $events = iterator_to_array($generator, false);
        $result = $generator->getReturn();

        self::assertCount(1, $events);
        self::assertSame(
            ["type" => "toolStreamEvent", "data" => ["value" => "hello"]],
            $events[0]->toArray(),
        );
        self::assertInstanceOf(JsonBlock::class, $result->content[0]);
        self::assertSame(["echo" => "hello"], $result->content[0]->json);
    }

    /** @param array<string, mixed> $input */
    private function runTool(
        FunctionTool $tool,
        array $input,
        ?StateStore $state = null,
    ): \Strands\Messages\ToolResultBlock {
        $generator = $tool->stream(
            new ToolContext(
                new ToolUseBlock($tool->name(), "tool-1", $input),
                new Agent(
                    new AgentConfig(new ScriptedModel([Events::text("ok")])),
                ),
                $state ?? new StateStore(),
            ),
        );
        iterator_to_array($generator, false);

        return $generator->getReturn();
    }

    /** @param array<string, mixed> $input */
    private function toolContext(string $name, array $input): ToolContext
    {
        return new ToolContext(
            new ToolUseBlock($name, "tool-1", $input),
            new Agent(new AgentConfig(new ScriptedModel([Events::text("ok")]))),
            new StateStore(),
        );
    }
}
