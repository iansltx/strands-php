<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Strands\A2A\A2AAgent;
use Strands\A2A\AgentExecutor;
use Strands\A2A\Server;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Messages\StopReason;
use Strands\MultiAgent\Swarm;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class A2AAgentTest extends TestCase
{
    public function testA2AAgentInvokeReturnsAgentResultAndInvocationState(): void
    {
        $worker = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse(
                        "remember",
                        "tool-1",
                        '{"value":"updated"}',
                    ),
                    Events::text("task complete"),
                ]),
                tools: [
                    new FunctionTool(
                        "remember",
                        "Stores invocation state.",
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
                name: "worker",
                id: "worker",
            ),
        );
        $client = new A2AAgent(
            new Server([new AgentExecutor($worker)]),
            "worker",
        );

        $result = $client->invoke(
            "do the task",
            new InvokeOptions(invocationState: ["trace" => "seed"]),
        );

        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame("task complete", $result->text());
        self::assertSame(["trace" => "updated"], $result->invocationState);
        self::assertSame("do the task", $worker->messages()[0]->text());
    }

    public function testA2AAgentInvokeBridgesMultiAgentResults(): void
    {
        $swarm = new Swarm(
            [
                "alpha" => $this->agent("alpha", "alpha result"),
                "beta" => $this->agent("beta", "beta result"),
            ],
            entryMemberId: "alpha",
        );
        $client = new A2AAgent(
            new Server([new AgentExecutor($swarm)]),
            "swarm",
        );

        $result = $client->invoke("coordinate this");

        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame("beta result", $result->text());
        self::assertCount(2, $result->messages);
        self::assertSame("coordinate this", $result->messages[0]->text());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testA2AAgentActsAsToolAndPropagatesInvocationState(): void
    {
        ini_set("memory_limit", "1024M");

        $worker = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse("remember", "tool-1", '{"value":"child"}'),
                    Events::text("child complete"),
                ]),
                tools: [
                    new FunctionTool(
                        "remember",
                        "Stores invocation state.",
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
                name: "worker",
                id: "worker",
            ),
        );
        $client = new A2AAgent(
            new Server([new AgentExecutor($worker)]),
            "worker",
        );
        $parent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse(
                        "worker",
                        "parent-tool-1",
                        '{"input":"child task"}',
                    ),
                    Events::text("parent complete"),
                ]),
                tools: [$client],
            ),
        );

        $result = $parent->invoke(
            "start",
            new InvokeOptions(invocationState: ["trace" => "seed"]),
        );

        self::assertSame("parent complete", $result->text());
        self::assertSame(["trace" => "child"], $result->invocationState);
        self::assertSame("child task", $worker->messages()[0]->text());
    }

    private function agent(string $id, string $text): Agent
    {
        return new Agent(
            new AgentConfig(
                model: new ScriptedModel([Events::text($text)]),
                name: $id,
                id: $id,
            ),
        );
    }
}
