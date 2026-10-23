<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\A2A\A2AAgent;
use Strands\A2A\AgentExecutor;
use Strands\A2A\Server;
use Strands\A2A\Task;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\MultiAgent\GraphBuilder;
use Strands\MultiAgent\GraphNodeResult;
use Strands\MultiAgent\GraphRunResult;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\MultiAgent\Swarm;
use Strands\MultiAgent\SwarmContext;
use Strands\MultiAgent\SwarmHandoff;
use Strands\MultiAgent\SwarmMemberResult;
use Strands\MultiAgent\SwarmResult;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class MultiAgentTest extends TestCase
{
    public function testGraphRunsFromStartAndFollowsConditionalEdges(): void
    {
        $router = $this->agent("router", "route:writer");
        $writer = $this->agent("writer", "draft complete");
        $reviewer = $this->agent("reviewer", "review complete");

        $graph = GraphBuilder::create()
            ->addNode("router", $router)
            ->addNode("writer", $writer)
            ->addNode("reviewer", $reviewer)
            ->startAt("router")
            ->addEdge(
                "router",
                "writer",
                static fn(
                    GraphNodeResult $result,
                    array $_history,
                ): bool => str_contains($result->text(), "writer"),
            )
            ->addEdge(
                "router",
                "reviewer",
                static fn(
                    GraphNodeResult $result,
                    array $_history,
                ): bool => str_contains($result->text(), "reviewer"),
            )
            ->addEdge("writer", "reviewer")
            ->build();

        $result = $graph->run("build a feature");

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(["router", "writer", "reviewer"], $result->path());
        self::assertSame("review complete", $result->text());
        self::assertSame("Original Task: build a feature\nInputs from previous nodes:\nFrom router:  - Agent: route:writer", $writer->messages()[0]->text());
        self::assertSame("Original Task: build a feature\nInputs from previous nodes:\nFrom writer:  - Agent: draft complete", $reviewer->messages()[0]->text());
    }

    public function testGraphSupportsNestedSwarmNodes(): void
    {
        $router = $this->agent("router", "route:team");
        $alpha = $this->agent("alpha", "alpha analysis");
        $beta = $this->agent("beta", "beta synthesis");
        $swarm = new Swarm(
            [
                "alpha" => $alpha,
                "beta" => $beta,
            ],
            entryMemberId: "alpha",
        );

        $graph = GraphBuilder::create()
            ->addNode("router", $router)
            ->addNode("team", $swarm)
            ->addEdge(
                "router",
                "team",
                static fn(
                    GraphNodeResult $result,
                    array $_history,
                ): bool => str_contains($result->text(), "team"),
            )
            ->build();

        $result = $graph->run("build a feature");

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(["router", "team"], $result->path());
        self::assertSame("beta synthesis", $result->text());
        self::assertCount(3, $result->agentResults());
        self::assertSame("Original Task: build a feature\nInputs from previous nodes:\nFrom router:  - Agent: route:team", $alpha->messages()[0]->text());
        self::assertStringContainsString(
            "alpha analysis",
            $beta->messages()[0]->text(),
        );
    }

    public function testGraphStopsWhenNoEdgeMatches(): void
    {
        $router = $this->agent("router", "route:none");
        $worker = $this->agent("worker", "should not run");

        $graph = GraphBuilder::create()
            ->addNode("router", $router)
            ->addNode("worker", $worker)
            ->addEdge(
                "router",
                "worker",
                static fn(
                    GraphNodeResult $result,
                    array $_history,
                ): bool => str_contains($result->text(), "worker"),
            )
            ->build();

        /** @var GraphRunResult $result */
        $result = $graph->run("route this");

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(["router"], $result->path());
        self::assertSame("router", $result->finalNodeId());
        self::assertSame("route:none", $result->text());
        self::assertSame([], $worker->messages());
    }

    public function testSwarmUsesSharedContextAcrossDeterministicHandoffs(): void
    {
        $alpha = $this->agent("alpha", "alpha result");
        $beta = $this->agent("beta", "beta result");
        $swarm = new Swarm(
            [
                "left" => $alpha,
                "right" => $beta,
            ],
            entryMemberId: "left",
        );

        /** @var SwarmResult $result */
        $result = $swarm->run("same input");

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(["left", "right"], $result->path());
        self::assertSame(
            [
                "left" => "alpha result",
                "right" => "beta result",
            ],
            $result->texts(),
        );
        self::assertSame("beta result", $result->text());
        self::assertSame("alpha result | beta result", $result->text(" | "));
        self::assertCount(1, $result->handoffs);
        self::assertSame("left", $result->handoffs[0]->fromMemberId);
        self::assertSame("right", $result->handoffs[0]->toMemberId);
        self::assertSame("same input", $alpha->messages()[0]->text());
        self::assertStringContainsString(
            "Original task",
            $beta->messages()[0]->text(),
        );
        self::assertStringContainsString(
            "same input",
            $beta->messages()[0]->text(),
        );
        self::assertStringContainsString(
            "alpha result",
            $beta->messages()[0]->text(),
        );
    }

    public function testSwarmSupportsCustomHandoffDecider(): void
    {
        $router = $this->agent("router", "route:reviewer");
        $writer = $this->agent("writer", "writer should not run");
        $reviewer = $this->agent("reviewer", "review complete");
        $swarm = new Swarm(
            [
                "router" => $router,
                "writer" => $writer,
                "reviewer" => $reviewer,
            ],
            entryMemberId: "router",
            handoffDecider: static function (
                SwarmMemberResult $result,
                SwarmContext $context,
            ): ?SwarmHandoff {
                if ($context->currentMemberId !== "router") {
                    return null;
                }

                return new SwarmHandoff(
                    fromMemberId: "router",
                    toMemberId: "reviewer",
                    message: "Please review the routed task.",
                );
            },
        );

        $result = $swarm->run("triage this");

        self::assertSame(["router", "reviewer"], $result->path());
        self::assertSame([], $writer->messages());
        self::assertStringContainsString(
            "Please review the routed task.",
            $reviewer->messages()[0]->text(),
        );
        self::assertStringContainsString(
            "route:reviewer",
            $reviewer->messages()[0]->text(),
        );
        self::assertSame("review complete", $result->text());
    }

    public function testA2AServerDispatchesTaskToAgentExecutor(): void
    {
        $agent = $this->agent("worker", "task complete");
        $server = new Server([new AgentExecutor($agent)]);
        $task = Task::create("do the task", "task-1");

        $result = $server->dispatch("worker", $task);

        self::assertSame("task-1", $result->taskId);
        self::assertSame("worker", $result->agentId);
        self::assertSame("task complete", $result->text);
        self::assertSame("do the task", $agent->messages()[0]->text());
    }

    public function testA2AAgentWrapperInvokesRegisteredExecutor(): void
    {
        $agent = $this->agent("worker", "task complete");
        $server = new Server([new AgentExecutor($agent)]);
        $client = new A2AAgent($server, "worker");

        $result = $client->invokeTask("do the task");

        self::assertSame(
            "worker-" . substr(sha1("worker|do the task|[]"), 0, 12),
            $result->taskId,
        );
        self::assertSame("worker", $result->agentId);
        self::assertSame("task complete", $result->text);
        self::assertSame("do the task", $agent->messages()[0]->text());
    }

    public function testA2AExecutorCanWrapSwarmOrchestrators(): void
    {
        $alpha = $this->agent("alpha", "alpha result");
        $beta = $this->agent("beta", "beta result");
        $swarm = new Swarm(
            [
                "alpha" => $alpha,
                "beta" => $beta,
            ],
            entryMemberId: "alpha",
        );
        $server = new Server([new AgentExecutor($swarm)]);

        $result = $server->dispatch(
            "swarm",
            Task::create("coordinate this", "task-2"),
        );

        self::assertSame("swarm", $result->agentId);
        self::assertSame("beta result", $result->text);
        self::assertInstanceOf(SwarmResult::class, $result->multiAgentResult);
        self::assertSame(["alpha", "beta"], $result->multiAgentResult->path());
        self::assertSame("completed", $result->metadata["multiAgentStatus"]);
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
