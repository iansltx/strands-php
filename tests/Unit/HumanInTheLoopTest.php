<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\VendedPlugins\HumanInTheLoop;

final class HumanInTheLoopTest extends TestCase
{
    public function testDefaultInterruptsAndResumesApprovedToolCall(): void
    {
        $calls = 0;
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse(
                        "delete_file",
                        "tool-1",
                        '{"path":"/tmp/a"}',
                    ),
                    Events::text("done"),
                ]),
                tools: [$this->countingTool("delete_file", $calls)],
                plugins: [new HumanInTheLoop()],
            ),
        );

        $result = $agent->invoke("delete it");

        self::assertSame(StopReason::Interrupt, $result->stopReason);
        self::assertTrue($result->isInterrupted());
        self::assertCount(1, $result->interrupts);
        self::assertSame("hitl-tool-1", $result->interrupts[0]->id);
        self::assertIsArray($result->interrupts[0]->reason);
        self::assertSame(
            'Tool "delete_file" requires human approval. Input: {"path":"/tmp/a"}',
            $result->interrupts[0]->reason["message"],
        );
        self::assertSame(0, $calls);

        $resumed = $agent->resume([$result->interrupts[0]->id => "yes"]);

        self::assertSame(StopReason::EndTurn, $resumed->stopReason);
        self::assertSame("done", $resumed->text());
        self::assertSame(1, $calls);
        self::assertFalse($agent->isInterrupted());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAllowedToolsBypassApprovalWithExactAndWildcardPatterns(): void
    {
        ini_set("memory_limit", "1024M");

        $readCalls = 0;
        $deleteCalls = 0;
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse("read_file", "tool-1", "{}"),
                    Events::toolUse("delete_file", "tool-2", "{}"),
                    Events::text("done"),
                ]),
                tools: [
                    $this->countingTool("read_file", $readCalls),
                    $this->countingTool("delete_file", $deleteCalls),
                ],
                plugins: [
                    new HumanInTheLoop(allowedTools: ["read_*", "delete_file"]),
                ],
            ),
        );

        $result = $agent->invoke("work");

        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame(1, $readCalls);
        self::assertSame(1, $deleteCalls);
        self::assertFalse($agent->isInterrupted());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNegatedWildcardRequiresApproval(): void
    {
        ini_set("memory_limit", "1024M");

        $safeCalls = 0;
        $dangerCalls = 0;
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse("safe_tool", "tool-1", "{}"),
                    Events::toolUse("danger_tool", "tool-2", "{}"),
                    Events::text("done"),
                ]),
                tools: [
                    $this->countingTool("safe_tool", $safeCalls),
                    $this->countingTool("danger_tool", $dangerCalls),
                ],
                plugins: [new HumanInTheLoop(allowedTools: ["*", "!danger_*"])],
            ),
        );

        $result = $agent->invoke("work");

        self::assertSame(StopReason::Interrupt, $result->stopReason);
        self::assertSame(1, $safeCalls);
        self::assertSame(0, $dangerCalls);
        self::assertSame("danger_tool", $result->interrupts[0]->reason["tool"]);

        $resumed = $agent->resume([$result->interrupts[0]->id => true]);

        self::assertSame(StopReason::EndTurn, $resumed->stopReason);
        self::assertSame(1, $dangerCalls);
    }

    public function testInlineAskApprovesAndDeniesWithoutInterrupting(): void
    {
        $approvedCalls = 0;
        $deniedCalls = 0;
        $prompts = [];
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse("approved_tool", "tool-1", "{}"),
                    Events::toolUse("denied_tool", "tool-2", "{}"),
                    Events::text("done"),
                ]),
                tools: [
                    $this->countingTool("approved_tool", $approvedCalls),
                    $this->countingTool("denied_tool", $deniedCalls),
                ],
                plugins: [
                    new HumanInTheLoop(
                        ask: static function (string $prompt) use (
                            &$prompts,
                        ): string {
                            $prompts[] = $prompt;

                            return str_contains($prompt, "approved_tool")
                                ? "y"
                                : "no";
                        },
                    ),
                ],
            ),
        );

        $result = $agent->invoke("work");

        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame(1, $approvedCalls);
        self::assertSame(0, $deniedCalls);
        self::assertCount(2, $prompts);
        self::assertFalse($agent->isInterrupted());

        $deniedResult = $agent->messages()[4]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $deniedResult);
        self::assertSame("error", $deniedResult->status);
        self::assertInstanceOf(TextBlock::class, $deniedResult->content[0]);
        self::assertStringContainsString(
            'Human approval denied for tool "denied_tool".',
            $deniedResult->content[0]->text,
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTrustResponsePersistsTrustedToolInAppState(): void
    {
        ini_set("memory_limit", "1024M");

        $calls = 0;
        $plugin = new HumanInTheLoop(enableTrust: true);
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse("deploy", "tool-1", "{}"),
                    Events::text("first done"),
                    Events::toolUse("deploy", "tool-2", "{}"),
                    Events::text("second done"),
                ]),
                tools: [$this->countingTool("deploy", $calls)],
                plugins: [$plugin],
            ),
        );

        $first = $agent->invoke("deploy once");
        self::assertSame(StopReason::Interrupt, $first->stopReason);

        $trusted = $agent->resume([$first->interrupts[0]->id => "t"]);

        self::assertSame(StopReason::EndTurn, $trusted->stopReason);
        self::assertSame(["deploy"], $plugin->trustedTools($agent));
        self::assertSame(
            ["deploy"],
            $agent->appState->get("hitl:trustedTools"),
        );
        self::assertSame(1, $calls);

        $second = $agent->invoke("deploy again");

        self::assertSame(StopReason::EndTurn, $second->stopReason);
        self::assertSame("second done", $second->text());
        self::assertSame(2, $calls);
        self::assertFalse($agent->isInterrupted());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNegationOverridesTrustAndDoesNotStoreNegatedTrust(): void
    {
        ini_set("memory_limit", "1024M");

        $calls = 0;
        $askCalls = 0;
        $plugin = new HumanInTheLoop(
            allowedTools: ["*", "!danger"],
            enableTrust: true,
            ask: static function () use (&$askCalls): string {
                $askCalls++;

                return "trust";
            },
        );
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse("danger", "tool-1", "{}"),
                    Events::text("first done"),
                    Events::toolUse("danger", "tool-2", "{}"),
                    Events::text("second done"),
                ]),
                tools: [$this->countingTool("danger", $calls)],
                plugins: [$plugin],
            ),
        );

        $agent->invoke("first");
        $agent->invoke("second");

        self::assertSame(2, $calls);
        self::assertSame(2, $askCalls);
        self::assertSame([], $plugin->trustedTools($agent));
        self::assertSame(null, $agent->appState->get("hitl:trustedTools"));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCustomApprovalAndTrustEvaluators(): void
    {
        ini_set("memory_limit", "1024M");

        $calls = 0;
        $plugin = new HumanInTheLoop(
            enableTrust: true,
            evaluate: static fn(mixed $response): bool => $response === "ship",
            evaluateTrust: static fn(mixed $response): bool => $response ===
                "remember",
            ask: static fn(): string => "remember",
        );
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse("release", "tool-1", "{}"),
                    Events::text("first done"),
                    Events::toolUse("release", "tool-2", "{}"),
                    Events::text("second done"),
                ]),
                tools: [$this->countingTool("release", $calls)],
                plugins: [$plugin],
            ),
        );

        $first = $agent->invoke("release once");
        $second = $agent->invoke("release again");

        self::assertSame(StopReason::EndTurn, $first->stopReason);
        self::assertSame(StopReason::EndTurn, $second->stopReason);
        self::assertSame(2, $calls);
        self::assertSame(["release"], $plugin->trustedTools($agent));
    }

    private function countingTool(string $name, int &$calls): FunctionTool
    {
        return new FunctionTool(
            $name,
            sprintf("Count calls to %s.", $name),
            ["type" => "object"],
            static function (
                array $_input,
                ToolContext $_context
            ) use (
                &$calls,
            ): string {
                $calls++;

                return "ok";
            },
        );
    }
}
