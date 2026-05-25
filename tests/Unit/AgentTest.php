<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\AgentEvent;
use Strands\Agent\InvokeOptions;
use Strands\Agent\StateStore;
use Strands\Exceptions\ConcurrentInvocationException;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Messages\StopReason;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class AgentTest extends TestCase
{
    public function testInvokeReturnsFinalTextAndStoresMessages(): void
    {
        $agent = new Agent(
            new AgentConfig(new ScriptedModel([Events::text("hello")])),
        );
        $result = $agent->invoke("hi");

        self::assertSame("hello", $result->text());
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertCount(2, $agent->messages());
    }

    public function testAgentExecutesToolAndContinuesLoop(): void
    {
        $model = new ScriptedModel([
            Events::toolUse("calculator", "calc-1", '{"a":2,"b":2}'),
            Events::text("The answer is 4."),
        ]);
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
            static fn(array $input): int|float => $input["a"] + $input["b"],
        );
        $agent = new Agent(new AgentConfig(model: $model, tools: [$tool]));
        $events = iterator_to_array($agent->stream("add"), false);
        $result = $agent->stream("done");
        foreach ($result as $_) {
        }

        self::assertNotEmpty(
            array_filter(
                $events,
                static fn(mixed $event): bool => $event instanceof AgentEvent &&
                    $event->type === "toolResult",
            ),
        );
        self::assertSame(3, $model->calls);
    }

    public function testUnknownToolProducesErrorToolResultAndContinues(): void
    {
        $model = new ScriptedModel([
            Events::toolUse("missing", "t1", "{}"),
            Events::text("I could not run that."),
        ]);
        $agent = new Agent(new AgentConfig($model));
        $result = $agent->invoke("use tool");

        self::assertSame("I could not run that.", $result->text());
        $block = $agent->messages()[2]->content[0];
        self::assertInstanceOf(
            \Strands\Messages\ToolResultBlock::class,
            $block,
        );
        self::assertSame("error", $block->status);
    }

    public function testInvokeSeedsInvocationStateForToolsAndResult(): void
    {
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse(
                        "remember",
                        "tool-1",
                        '{"value":"updated"}',
                    ),
                    Events::text("done"),
                ]),
                tools: [
                    new FunctionTool(
                        "remember",
                        "Records invocation state.",
                        [
                            "type" => "object",
                            "required" => ["value"],
                            "properties" => [
                                "value" => ["type" => "string"],
                            ],
                        ],
                        static function (
                            array $input,
                            ToolContext $context,
                        ): string {
                            self::assertSame(
                                "seed",
                                $context->invocationState->get("trace"),
                            );
                            $context->invocationState->set(
                                "trace",
                                $input["value"],
                            );
                            $context->invocationState->set("seen", true);

                            return "stored";
                        },
                    ),
                ],
            ),
        );

        $result = $agent->invoke(
            "go",
            new InvokeOptions(invocationState: ["trace" => "seed"]),
        );

        self::assertSame("done", $result->text());
        self::assertSame(
            ["trace" => "updated", "seen" => true],
            $result->invocationState,
        );
    }

    public function testHooksAreDispatched(): void
    {
        $model = new ScriptedModel([
            Events::toolUse("ping", "t1", "{}"),
            Events::text("pong"),
        ]);
        $agent = new Agent(
            new AgentConfig(
                $model,
                tools: [
                    new FunctionTool(
                        "ping",
                        "Pings.",
                        ["type" => "object"],
                        static fn(): string => "pong",
                    ),
                ],
            ),
        );
        $seen = [];
        $agent->addHook(BeforeInvocationEvent::class, static function () use (
            &$seen,
        ): void {
            $seen[] = "before";
        });
        $agent->addHook(AfterToolCallEvent::class, static function () use (
            &$seen,
        ): void {
            $seen[] = "tool";
        });

        $agent->invoke("go");

        self::assertSame(["before", "tool"], $seen);
    }

    public function testAgentAsToolDoesNotPreserveContextByDefault(): void
    {
        $child = new Agent(
            new AgentConfig(
                new ScriptedModel([Events::text("child")]),
                name: "Child Agent",
            ),
        );
        $tool = $child->asTool();
        $parent = new Agent(
            new AgentConfig(new ScriptedModel([Events::text("ok")])),
        );
        $generator = $tool->stream(
            new \Strands\Tools\ToolContext(
                new \Strands\Messages\ToolUseBlock("child_agent", "t1", [
                    "input" => "hi",
                ]),
                $parent,
                new \Strands\Agent\StateStore(),
            ),
        );
        iterator_to_array($generator, false);

        $block = $generator->getReturn()->content[0];
        self::assertInstanceOf(\Strands\Messages\TextBlock::class, $block);
        self::assertSame("child", $block->text);
        self::assertCount(0, $child->messages());
    }

    public function testAgentAsToolPropagatesInvocationStateBackToParent(): void
    {
        $child = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse(
                        "remember",
                        "child-tool-1",
                        '{"value":"child"}',
                    ),
                    Events::text("child complete"),
                ]),
                tools: [
                    new FunctionTool(
                        "remember",
                        "Stores child state.",
                        [
                            "type" => "object",
                            "required" => ["value"],
                            "properties" => [
                                "value" => ["type" => "string"],
                            ],
                        ],
                        static function (
                            array $input,
                            ToolContext $context,
                        ): string {
                            self::assertSame(
                                "seed",
                                $context->invocationState->get("trace"),
                            );
                            $context->invocationState->set(
                                "trace",
                                $input["value"],
                            );

                            return "stored";
                        },
                    ),
                ],
                name: "Child Agent",
            ),
        );
        $tool = $child->asTool();
        $parent = new Agent(
            new AgentConfig(new ScriptedModel([Events::text("ok")])),
        );
        $state = new StateStore(["trace" => "seed"]);
        $generator = $tool->stream(
            new ToolContext(
                new \Strands\Messages\ToolUseBlock("child_agent", "t1", [
                    "input" => "hi",
                ]),
                $parent,
                $state,
            ),
        );
        iterator_to_array($generator, false);

        $block = $generator->getReturn()->content[0];
        self::assertInstanceOf(\Strands\Messages\TextBlock::class, $block);
        self::assertSame("child complete", $block->text);
        self::assertSame(["trace" => "child"], $state->all());
        self::assertCount(0, $child->messages());
    }

    public function testConcurrentInvocationIsRejected(): void
    {
        $agent = new Agent(
            new AgentConfig(new ScriptedModel([Events::text("hello")])),
        );
        $stream = $agent->stream("hi");
        $stream->current();

        $this->expectException(ConcurrentInvocationException::class);
        $agent->invoke("again");
    }
}
