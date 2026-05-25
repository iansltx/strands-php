<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Exceptions\ConcurrentInvocationException;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\FunctionTool;
use Strands\Tools\StaticToolProvider;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolRegistry;
use Strands\Tools\ToolStreamEvent;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class ToolErgonomicsTest extends TestCase
{
    /**
     * Formats a greeting and echoes the tool-use identifier.
     *
     * @return array{message: string, toolUseId: string|null}
     */
    public static function greet(
        string $name,
        ?int $age = null,
        ?ToolContext $context = null,
    ): array {
        return [
            "message" =>
                $age === null
                    ? "Hello " . $name
                    : sprintf("Hello %s (%d)", $name, $age),
            "toolUseId" => $context?->toolUse->toolUseId,
        ];
    }

    public function testFunctionToolFromCallableInfersSchemaAndInjectsContext(): void
    {
        $tool = FunctionTool::fromCallable(
            [self::class, "greet"],
            "greet_user",
        );
        $schema = $tool->spec()->inputSchema;

        self::assertSame("greet_user", $tool->name());
        self::assertSame(["name"], $schema["required"]);
        self::assertSame("string", $schema["properties"]["name"]["type"]);
        self::assertSame(
            ["integer", "null"],
            $schema["properties"]["age"]["type"],
        );

        $agent = new Agent(
            new AgentConfig(new ScriptedModel([Events::text("ok")])),
        );
        $generator = $tool->stream(
            new \Strands\Tools\ToolContext(
                new \Strands\Messages\ToolUseBlock("greet_user", "call-1", [
                    "name" => "Ada",
                ]),
                $agent,
                new \Strands\Agent\StateStore(),
            ),
        );
        iterator_to_array($generator, false);
        $result = $generator->getReturn();
        $block = $result->content[0];

        self::assertInstanceOf(\Strands\Messages\JsonBlock::class, $block);
        self::assertSame("Hello Ada", $block->json["message"]);
        self::assertSame("call-1", $block->json["toolUseId"]);
    }

    public function testToolRegistryAcceptsAgentsCallablesAndProviders(): void
    {
        $child = new Agent(
            new AgentConfig(
                model: new ScriptedModel([Events::text("child")]),
                name: "Child Agent",
            ),
        );
        $provider = new StaticToolProvider([[self::class, "greet"]]);
        $registry = new ToolRegistry([$child, $provider]);

        self::assertNotNull($registry->get("child_agent"));
        self::assertNotNull($registry->get("greet"));
        self::assertCount(1, $registry->providers());
    }

    public function testToolRegistryAcceptsProviderLikeObjects(): void
    {
        $provider = new class {
            /** @return list<callable> */
            public function tools(): array
            {
                return [[ToolErgonomicsTest::class, "greet"]];
            }
        };
        $registry = new ToolRegistry([$provider]);

        self::assertNotNull($registry->get("greet"));
        self::assertSame($provider, $registry->providers()[0]);
    }

    public function testDirectToolCallsSupportNameAndProxyNormalization(): void
    {
        $tool = new FunctionTool(
            "snake-case",
            "Greets a user.",
            [
                "type" => "object",
                "required" => ["name"],
                "properties" => ["name" => ["type" => "string"]],
            ],
            static fn(array $input): string => "Hello " . $input["name"],
        );
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([Events::text("ok")]),
                tools: [$tool],
            ),
        );

        self::assertSame(
            "Hello Ada",
            $agent->callTool("snake-case", ["name" => "Ada"]),
        );
        $snakeCaseTool = \Closure::fromCallable([
            $agent->tools(),
            "snake_case",
        ]);

        self::assertSame("Hello Ada", $snakeCaseTool(["name" => "Ada"]));
    }

    public function testDirectToolCallRecordingAppendsSyntheticMessages(): void
    {
        $tool = new FunctionTool(
            "greet",
            "Greets a user.",
            [
                "type" => "object",
                "required" => ["name"],
                "properties" => ["name" => ["type" => "string"]],
            ],
            static fn(array $input): string => "Hello " . $input["name"],
        );
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([Events::text("ok")]),
                tools: [$tool],
            ),
        );

        $result = $agent->callToolResult("greet", ["name" => "Ada"], true);

        self::assertCount(2, $agent->messages());
        self::assertInstanceOf(
            ToolResultBlock::class,
            $agent->messages()[1]->content[0],
        );
        self::assertSame("success", $result->status);
    }

    public function testDirectToolHandlesSupportInvokeAndStream(): void
    {
        $tool = new FunctionTool(
            "calculator",
            "Adds numbers.",
            [
                "type" => "object",
                "required" => ["a", "b"],
                "properties" => [
                    "a" => ["type" => "number"],
                    "b" => ["type" => "number"],
                ],
            ],
            static function (array $input): \Generator {
                yield new ToolStreamEvent(["phase" => "adding"]);

                return ["sum" => $input["a"] + $input["b"]];
            },
        );
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([Events::text("ok")]),
                tools: [$tool],
            ),
        );

        self::assertSame(
            ["sum" => 5],
            $agent->tool()->CALCULATOR->invoke(["a" => 2, "b" => 3]),
        );
        self::assertSame(
            ["sum" => 7],
            $agent->tool()->calculator->invoke(["a" => 3, "b" => 4]),
        );
        $calculatorTool = \Closure::fromCallable([
            $agent->tools(),
            "calculator",
        ]);

        self::assertSame(["sum" => 9], $calculatorTool(["a" => 4, "b" => 5]));

        $calculator = $agent->tool()->calculator;
        $recorded = $calculator->record()->result([
            "a" => 5,
            "b" => 6,
        ]);

        self::assertSame("success", $recorded->status);
        self::assertCount(2, $agent->messages());

        $stream = $calculator->stream(["a" => 1, "b" => 2]);
        $events = iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertCount(1, $events);
        self::assertInstanceOf(ToolStreamEvent::class, $events[0]);
        self::assertSame(["phase" => "adding"], $events[0]->data);
        self::assertSame("success", $result->status);
        self::assertInstanceOf(JsonBlock::class, $result->content[0]);
        self::assertSame(["sum" => 3], $result->content[0]->json);
    }

    public function testRecordingDirectToolCallsDuringInvocationIsGuarded(): void
    {
        $inner = new FunctionTool(
            "inner",
            "Inner tool.",
            ["type" => "object"],
            static fn(): string => "inner",
        );
        $outer = new FunctionTool(
            "outer",
            "Outer tool.",
            ["type" => "object"],
            static function (array $input, ToolContext $context): string {
                unset($input);

                try {
                    $context->agent->callTool("inner", [], true);
                } catch (ConcurrentInvocationException) {
                    return "guarded";
                }

                return "unguarded";
            },
        );
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse("outer", "outer-1", "{}"),
                    Events::text("done"),
                ]),
                tools: [$inner, $outer],
            ),
        );

        $result = $agent->invoke("go");
        $toolResult = $agent->messages()[2]->content[0];

        self::assertSame("done", $result->text());
        self::assertCount(4, $agent->messages());
        self::assertInstanceOf(ToolResultBlock::class, $toolResult);
        self::assertInstanceOf(TextBlock::class, $toolResult->content[0]);
        self::assertSame("guarded", $toolResult->content[0]->text);
    }
}
