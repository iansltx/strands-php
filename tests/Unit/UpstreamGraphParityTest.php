<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\TextBlock;
use Strands\Models\Usage;
use Strands\MultiAgent\ExecutionSupport;
use Strands\MultiAgent\Graph;
use Strands\MultiAgent\GraphBuilder;
use Strands\MultiAgent\GraphEdge;
use Strands\MultiAgent\GraphNodeResult;
use Strands\MultiAgent\GraphRunResult;
use Strands\MultiAgent\MultiAgentEvent;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\MultiAgent\SharedContext;
use Strands\Tools\StructuredOutputTool;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\MultiAgent\GraphParityFixtures;
use Strands\Tests\Fixtures\MultiAgent\PersistentFakeOrchestrator;
use Strands\Tests\Fixtures\MultiAgent\StatusOrchestrator;
use Strands\Tests\Fixtures\ScriptedModel;

/**
 * Parity coverage for the Python `strands.multiagent.graph` upstream target.
 *
 * Each test maps to one audited gap: DAG fan-out/fan-in, invocation-state edge
 * conditions, failed node statuses, reasoning filtering in dependencies, fan-in
 * resume with bypassed siblings, shared context/accounting persistence, cached
 * token accumulation, and finalize-before-yield.
 */
final class UpstreamGraphParityTest extends TestCase
{
    // ---------------------------------------------------------------------
    // Gap 1: fan-out / fan-in join semantics
    // ---------------------------------------------------------------------

    public function testGraphFansOutToEverySatisfiedSuccessorInOneBatch(): void
    {
        $root = $this->agent("root", "root done");
        $left = $this->agent("left", "left done");
        $right = $this->agent("right", "right done");

        $graph = GraphBuilder::create()
            ->addNode("root", $root)
            ->addNode("left", $left)
            ->addNode("right", $right)
            ->startAt("root")
            ->addEdge("root", "left")
            ->addEdge("root", "right")
            ->build();

        $result = $graph->run("fan out");

        // Both successors of the root run, rather than only the first matching edge.
        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(["root", "left", "right"], $result->path());
        self::assertCount(2, $left->messages());
        self::assertCount(2, $right->messages());
        self::assertSame("Original Task: fan out\nInputs from previous nodes:\nFrom root:  - Agent: root done", $left->messages()[0]->text());
        self::assertSame("Original Task: fan out\nInputs from previous nodes:\nFrom root:  - Agent: root done", $right->messages()[0]->text());
    }

    public function testGraphFansInAndJoinsEverySatisfiedPredecessorOutput(): void
    {
        $root = $this->agent("root", "root done");
        $left = $this->agent("left", "left analysis");
        $right = $this->agent("right", "right analysis");
        $join = $this->agent("join", "joined");

        $graph = GraphBuilder::create()
            ->addNode("root", $root)
            ->addNode("left", $left)
            ->addNode("right", $right)
            ->addNode("join", $join)
            ->startAt("root")
            ->addEdge("root", "left")
            ->addEdge("root", "right")
            ->addEdge("left", "join")
            ->addEdge("right", "join")
            ->build();

        $result = $graph->run("fan in");

        self::assertSame(
            ["root", "left", "right", "join"],
            $result->path(),
        );

        // The fan-in node receives both predecessor outputs, not just one.
        $joinInput = $join->messages()[0]->text();
        self::assertStringContainsString("left analysis", $joinInput);
        self::assertStringContainsString("right analysis", $joinInput);
        self::assertSame("joined", $result->text());
    }

    public function testNestedGraphForwardsEachValidatedStructuredOutputAsText(): void
    {
        $schema = [
            'type' => 'object', 'required' => ['category'], 'properties' => ['category' => ['type' => 'string']],
        ];
        $billing = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::toolUse(StructuredOutputTool::NAME, 'billing-1', '{"category":"billing"}')]),
            structuredOutputSchema: $schema,
        ));
        $urgent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::toolUse(StructuredOutputTool::NAME, 'urgent-1', '{"category":"urgent"}')]),
            structuredOutputSchema: $schema,
        ));
        $inner = GraphBuilder::create()->addNode('billing', $billing)->addNode('urgent', $urgent)
            ->startAt('billing')->entryPoint('urgent')->build();
        $specialist = $this->agent('specialist', 'Handled');
        $outer = GraphBuilder::create()->addNode('classify', $inner)->addNode('specialist', $specialist)
            ->startAt('classify')->addEdge('classify', 'specialist')->build();

        self::assertSame('Handled', $outer->run('Double charged')->text());
        $input = $specialist->messages()[0];
        $texts = [];
        foreach ($input->content as $part) {
            self::assertInstanceOf(TextBlock::class, $part);
            $texts[] = $part->text;
        }
        self::assertSame([
            'Original Task: Double charged', "\nInputs from previous nodes:", "\nFrom classify:",
            '{"category":"billing"}', '{"category":"urgent"}',
        ], $texts);
    }

    public function testGraphRunsMultipleEntryPointsAsConcurrentRoots(): void
    {
        $alpha = $this->agent("alpha", "alpha done");
        $beta = $this->agent("beta", "beta done");

        $graph = GraphBuilder::create()
            ->addNode("alpha", $alpha)
            ->addNode("beta", $beta)
            ->startAt("alpha")
            ->entryPoint("beta")
            ->build();

        $result = $graph->run("parallel roots");

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(["alpha", "beta"], $result->path());
        self::assertSame(["alpha", "beta"], $graph->entryNodeIds());
    }

    public function testGraphEmitsHandoffEventCarryingWholeBatch(): void
    {
        $root = $this->agent("root", "root done");
        $left = $this->agent("left", "left done");
        $right = $this->agent("right", "right done");

        $graph = GraphBuilder::create()
            ->addNode("root", $root)
            ->addNode("left", $left)
            ->addNode("right", $right)
            ->startAt("root")
            ->addEdge("root", "left")
            ->addEdge("root", "right")
            ->build();

        $handoffs = [];
        $graph->addHook("multiAgentHandoff", static function (
            MultiAgentEvent $event,
        ) use (&$handoffs): void {
            $handoffs[] = $event->data;
        });

        $graph->run("batch handoff");

        self::assertCount(1, $handoffs);
        self::assertSame(["root"], $handoffs[0]["fromNodeIds"]);
        self::assertSame(["left", "right"], $handoffs[0]["toNodeIds"]);
    }

    public function testGraphSkipsSuccessorsWhoseConditionIsNotSatisfied(): void
    {
        $root = $this->agent("root", "route:left");
        $left = $this->agent("left", "left done");
        $right = $this->agent("right", "should not run");

        $graph = GraphBuilder::create()
            ->addNode("root", $root)
            ->addNode("left", $left)
            ->addNode("right", $right)
            ->startAt("root")
            ->addEdge(
                "root",
                "left",
                static fn(
                    GraphNodeResult $result,
                    array $_history,
                ): bool => str_contains($result->text(), "left"),
            )
            ->addEdge(
                "root",
                "right",
                static fn(
                    GraphNodeResult $result,
                    array $_history,
                ): bool => str_contains($result->text(), "right"),
            )
            ->build();

        $result = $graph->run("route");

        self::assertSame(["root", "left"], $result->path());
        self::assertSame([], $right->messages());
    }

    // ---------------------------------------------------------------------
    // Gap 2: edge conditions receive invocation state (a92502f5)
    // ---------------------------------------------------------------------

    public function testEdgeConditionReceivesInvocationState(): void
    {
        $router = $this->agent("router", "route");
        $writer = $this->agent("writer", "draft complete");
        $reviewer = $this->agent("reviewer", "should not run");

        $seen = [];
        $graph = GraphBuilder::create()
            ->addNode("router", $router)
            ->addNode("writer", $writer)
            ->addNode("reviewer", $reviewer)
            ->startAt("router")
            ->addEdge(
                "router",
                "writer",
                static function (
                    GraphNodeResult $_result,
                    array $_history,
                    array $invocationState,
                ) use (&$seen): bool {
                    $seen[] = $invocationState;

                    return ($invocationState["route"] ?? "") === "writer";
                },
            )
            ->addEdge(
                "router",
                "reviewer",
                static function (
                    GraphNodeResult $_result,
                    array $_history,
                    array $invocationState,
                ): bool {
                    return ($invocationState["route"] ?? "") === "reviewer";
                },
            )
            ->build();

        $result = $graph->run("route please", new InvokeOptions(
            invocationState: ["route" => "writer"],
        ));

        self::assertSame(["router", "writer"], $result->path());
        self::assertNotEmpty($seen);
        self::assertSame(["route" => "writer"], $seen[0]);
        self::assertSame([], $reviewer->messages());
    }

    public function testLegacyEdgeConditionIgnoresInvocationState(): void
    {
        $router = $this->agent("router", "route:writer");
        $writer = $this->agent("writer", "draft complete");
        $reviewer = $this->agent("reviewer", "should not run");

        $graph = GraphBuilder::create()
            ->addNode("router", $router)
            ->addNode("writer", $writer)
            ->addNode("reviewer", $reviewer)
            ->startAt("router")
            // Two-argument condition: upstream calls it with state alone.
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
            ->build();

        $result = $graph->run("route please", new InvokeOptions(
            invocationState: ["unrelated" => true],
        ));

        self::assertSame(["router", "writer"], $result->path());
        self::assertSame([], $reviewer->messages());
    }

    public function testEdgeDetectsInvocationStateConvention(): void
    {
        $legacy = new GraphEdge(
            "a",
            "b",
            static fn(
                GraphNodeResult $_result,
                array $_history,
            ): bool => true,
        );
        $contextAware = new GraphEdge(
            "a",
            "b",
            static fn(
                GraphNodeResult $_result,
                array $_history,
                array $invocationState,
            ): bool => $invocationState !== [],
        );
        $unconditional = new GraphEdge("a", "b");

        self::assertFalse($legacy->acceptsInvocationState());
        self::assertTrue($contextAware->acceptsInvocationState());
        self::assertFalse($unconditional->acceptsInvocationState());
        self::assertTrue($unconditional->allows(
            $this->placeholderNodeResult("a"),
            [],
        ));
    }

    public function testInvocationStateFlagsSkipBranchesAtRuntime(): void
    {
        $a = $this->agent("A", "a done");
        $b = $this->agent("B", "b done");
        $c = $this->agent("C", "c done");

        $graph = GraphBuilder::create()
            ->addNode("A", $a)
            ->addNode("B", $b)
            ->addNode("C", $c)
            ->startAt("A")
            ->addEdge(
                "A",
                "B",
                static function (
                    GraphNodeResult $_result,
                    array $_history,
                    array $invocationState,
                ): bool {
                    return !($invocationState["skip_flag"] ?? false);
                },
            )
            ->addEdge(
                "A",
                "C",
                static function (
                    GraphNodeResult $_result,
                    array $_history,
                    array $invocationState,
                ): bool {
                    return (bool) ($invocationState["skip_flag"] ?? false);
                },
            )
            ->addEdge("B", "C")
            ->build();

        $skipped = $graph->run("resume me", new InvokeOptions(
            invocationState: ["skip_flag" => true],
        ));

        self::assertSame(["A", "C"], $skipped->path());
        self::assertSame([], $b->messages());
    }

    // ---------------------------------------------------------------------
    // Gap 3: failed node statuses (7b37466d)
    // ---------------------------------------------------------------------

    public function testNodeReportingFailedStatusIsRoutedToFailedNodes(): void
    {
        $failing = new StatusOrchestrator(
            "failing_multiagent_node",
            "nested failure",
            MultiAgentStatus::Failed,
        );

        $graph = GraphBuilder::create()
            ->addNode("failing_multiagent_node", $failing)
            ->build();

        $result = $graph->run("test nested failure routing");

        self::assertSame(MultiAgentStatus::Failed, $result->status());
        self::assertSame(
            ["failing_multiagent_node"],
            $result->failedNodeIds(),
        );
        self::assertSame([], $result->completedNodeIds());
        self::assertSame(0, $result->completedNodes());
        self::assertSame(1, $result->failedNodes());
    }

    public function testFailedNodeStatusPropagatesToGraphResult(): void
    {
        $failing = $this->failingAgent("failing", "boom");
        $graph = GraphBuilder::create()
            ->addNode("failing", $failing)
            ->build();

        $result = $graph->run("fail please");

        self::assertSame(MultiAgentStatus::Failed, $result->status());
        self::assertSame(["failing"], $result->failedNodeIds());
        self::assertSame("failed", $result->jsonSerialize()["status"]);
    }

    public function testFailedNodeDoesNotPreventSiblingsFromCompleting(): void
    {
        $ok = $this->agent("ok", "ok done");
        $failing = new StatusOrchestrator(
            "broken",
            "nested failure",
            MultiAgentStatus::Failed,
        );

        $graph = GraphBuilder::create()
            ->addNode("ok", $ok)
            ->addNode("broken", $failing)
            ->startAt("ok")
            ->entryPoint("broken")
            ->build();

        $result = $graph->run("mixed");

        self::assertSame(MultiAgentStatus::Failed, $result->status());
        self::assertEqualsCanonicalizing(["ok", "broken"], $result->path());
        self::assertSame(["ok"], $result->completedNodeIds());
        self::assertSame(["broken"], $result->failedNodeIds());
    }

    public function testFailedNodeOutputIsNotForwardedToSuccessors(): void
    {
        $root = $this->agent("root", "root done");
        $broken = new StatusOrchestrator(
            "broken",
            "nested failure",
            MultiAgentStatus::Failed,
        );
        $downstream = $this->agent("downstream", "downstream done");

        $graph = GraphBuilder::create()
            ->addNode("root", $root)
            ->addNode("broken", $broken)
            ->addNode("downstream", $downstream)
            ->startAt("root")
            ->entryPoint("broken")
            ->addEdge("root", "downstream")
            ->addEdge("broken", "downstream")
            ->build();

        $result = $graph->run("failed dependency");

        // The healthy root still nominates the shared successor. The failed node's
        // outgoing edge is pruned and contributes no output to its input.
        self::assertContains("downstream", $result->path());
        self::assertStringNotContainsString(
            "nested failure",
            $downstream->messages()[0]->text(),
        );
        self::assertStringContainsString(
            "root done",
            $downstream->messages()[0]->text(),
        );
    }

    // ---------------------------------------------------------------------
    // Gap 4: reasoning filtering in dependencies (42b4c815)
    // ---------------------------------------------------------------------

    public function testDependencyReasoningBlocksAreNotForwardedDownstream(): void
    {
        $agentA = new Agent(
            new AgentConfig(
                model: GraphParityFixtures::reasoningThenTextModel(
                    "private reasoning",
                    "from-a",
                ),
                name: "a",
                id: "a",
            ),
        );
        $agentB = $this->agent("b", "b done");

        $graph = GraphBuilder::create()
            ->addNode("a", $agentA)
            ->addNode("b", $agentB)
            ->startAt("a")
            ->addEdge("a", "b")
            ->build();

        $graph->run("task-input");

        $input = $agentB->messages()[0]->text();
        self::assertSame("Original Task: task-input\nInputs from previous nodes:\nFrom a:  - Agent: from-a", $input);
        self::assertStringNotContainsString("private reasoning", $input);
    }

    public function testDependencyTextNeverIncludesReasoningForFanIn(): void
    {
        $agentA = new Agent(
            new AgentConfig(
                model: GraphParityFixtures::reasoningThenTextModel(
                    "secret chain of thought",
                    "from-a",
                ),
                name: "a",
                id: "a",
            ),
        );
        $agentB = $this->agent("b", "from-b");
        $join = $this->agent("join", "joined");

        $graph = GraphBuilder::create()
            ->addNode("a", $agentA)
            ->addNode("b", $agentB)
            ->addNode("join", $join)
            ->startAt("a")
            ->entryPoint("b")
            ->addEdge("a", "join")
            ->addEdge("b", "join")
            ->build();

        $graph->run("task-input");

        $input = $join->messages()[0]->text();
        self::assertStringContainsString("from-a", $input);
        self::assertStringContainsString("from-b", $input);
        self::assertStringNotContainsString(
            "secret chain of thought",
            $input,
        );
    }

    public function testAgentResultTextIgnoresReasoningBlocks(): void
    {
        $message = Message::assistant([
            new ReasoningBlock(text: "hidden"),
            new TextBlock("visible"),
        ]);

        self::assertSame("visible", $message->text());
    }

    // ---------------------------------------------------------------------
    // Gap 5: fan-in resume and bypassed siblings (b0ff5ef3, 3755b689)
    // ---------------------------------------------------------------------

    public function testBypassedNodeDoesNotBlockResumeOfItsJoinTarget(): void
    {
        $a = $this->orchestrator("A", "a done");
        $b = $this->orchestrator("B", "b done");
        $c = $this->orchestrator("C", "c done");

        $graph = GraphBuilder::create()
            ->addNode("A", $a)
            ->addNode("B", $b)
            ->addNode("C", $c)
            ->startAt("A")
            ->addEdge(
                "A",
                "B",
                static function (
                    GraphNodeResult $_result,
                    array $_history,
                    array $invocationState,
                ): bool {
                    return !($invocationState["skip_flag"] ?? false);
                },
            )
            ->addEdge(
                "A",
                "C",
                static function (
                    GraphNodeResult $_result,
                    array $_history,
                    array $invocationState,
                ): bool {
                    return (bool) ($invocationState["skip_flag"] ?? false);
                },
            )
            ->addEdge("B", "C")
            ->build();

        // Simulate: A completed, B bypassed (never ran), C interrupted.
        $state = $graph->serializeState(
            $this->resultWithStatuses([
                ["A", MultiAgentStatus::Completed, "a done"],
                ["C", MultiAgentStatus::Interrupted, ""],
            ]),
            ["skip_flag" => true],
        );

        self::assertContains("C", $state["nextNodesToExecute"]);
        self::assertNotContains("B", $state["nextNodesToExecute"]);
    }

    public function testParallelFanInStillWaitsForAllLiveSources(): void
    {
        $a = $this->orchestrator("A", "a done");
        $b = $this->orchestrator("B", "b done");
        $c = $this->orchestrator("C", "c done");

        $graph = GraphBuilder::create()
            ->addNode("A", $a)
            ->addNode("B", $b)
            ->addNode("C", $c)
            ->startAt("A")
            ->entryPoint("B")
            ->addEdge("A", "C")
            ->addEdge("B", "C")
            ->build();

        // Only A completed; B is touched (interrupted) but not finished.
        $state = $graph->serializeState(
            $this->resultWithStatuses([
                ["A", MultiAgentStatus::Completed, "a done"],
                ["B", MultiAgentStatus::Interrupted, ""],
            ]),
        );

        self::assertNotContains("C", $state["nextNodesToExecute"]);
        self::assertContains("B", $state["nextNodesToExecute"]);
    }

    public function testNodeWithOnlyBypassedSourceIsNotReadyForResume(): void
    {
        $a = $this->orchestrator("A", "a done");
        $b = $this->orchestrator("B", "b done");
        $c = $this->orchestrator("C", "c done");

        $graph = GraphBuilder::create()
            ->addNode("A", $a)
            ->addNode("B", $b)
            ->addNode("C", $c)
            ->startAt("A")
            ->addEdge(
                "A",
                "B",
                static function (
                    GraphNodeResult $_result,
                    array $_history,
                    array $invocationState,
                ): bool {
                    return !($invocationState["skip_flag"] ?? false);
                },
            )
            ->addEdge("B", "C")
            ->build();

        $state = $graph->serializeState(
            $this->resultWithStatuses([
                ["A", MultiAgentStatus::Completed, "a done"],
            ]),
            ["skip_flag" => true],
        );

        self::assertNotContains("C", $state["nextNodesToExecute"]);
        self::assertNotContains("B", $state["nextNodesToExecute"]);
    }

    public function testInFlightSiblingKeepsFanInOutOfResumeFrontier(): void
    {
        $root = $this->orchestrator("root", "root done");
        $left = $this->orchestrator("left", "left done");
        $right = $this->orchestrator("right", "right done");
        $join = $this->orchestrator("join", "joined");

        $graph = GraphBuilder::create()
            ->addNode("root", $root)
            ->addNode("left", $left)
            ->addNode("right", $right)
            ->addNode("join", $join)
            ->startAt("root")
            ->addEdge("root", "left")
            ->addEdge("root", "right")
            ->addEdge("left", "join")
            ->addEdge("right", "join")
            ->build();

        // `left` completed while `right` is still executing (in flight).
        $state = $graph->serializeState(
            $this->resultWithStatuses([
                ["root", MultiAgentStatus::Completed, "root done"],
                ["left", MultiAgentStatus::Completed, "left done"],
                ["right", MultiAgentStatus::Executing, ""],
            ]),
        );

        self::assertContains("right", $state["nextNodesToExecute"]);
        self::assertNotContains("join", $state["nextNodesToExecute"]);
    }

    public function testResumeExecutesBypassedJoinTargetEndToEnd(): void
    {
        $a = $this->orchestrator("A", "a done");
        $b = $this->orchestrator("B", "b done");
        $c = $this->orchestrator("C", "c done");

        $enterB = static function (
            GraphNodeResult $_result,
            array $_history,
            array $invocationState,
        ): bool {
            return !($invocationState["skip_flag"] ?? false);
        };
        $bypassToC = static function (
            GraphNodeResult $_result,
            array $_history,
            array $invocationState,
        ): bool {
            return (bool) ($invocationState["skip_flag"] ?? false);
        };

        $builder = fn(): GraphBuilder => GraphBuilder::create()
            ->addNode("A", $this->orchestrator("A", "a done"))
            ->addNode("B", $this->orchestrator("B", "b done"))
            ->addNode("C", $this->orchestrator("C", "c done"))
            ->startAt("A")
            ->addEdge("A", "B", $enterB)
            ->addEdge("A", "C", $bypassToC)
            ->addEdge("B", "C");

        $graph = $builder()->build();
        $state = $graph->serializeState(
            $this->resultWithStatuses([
                ["A", MultiAgentStatus::Completed, "a done"],
                ["C", MultiAgentStatus::Interrupted, ""],
            ]),
            ["skip_flag" => true],
        );

        $resumedB = $this->orchestrator("B", "should not execute");
        $resumedC = $this->orchestrator("C", "c resumed");
        $resumed = GraphBuilder::create()
            ->addNode("A", $this->orchestrator("A", "should not execute"))
            ->addNode("B", $resumedB)
            ->addNode("C", $resumedC)
            ->startAt("A")
            ->addEdge("A", "B", $enterB)
            ->addEdge("A", "C", $bypassToC)
            ->addEdge("B", "C")
            ->build();
        $resumed->deserializeState($state);

        $result = $resumed->run("resume", new InvokeOptions(
            invocationState: ["skip_flag" => true],
        ));

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertContains("C", $result->path());
        self::assertSame(1, $resumedC->calls());
        self::assertSame(0, $resumedB->calls());
    }

    // ---------------------------------------------------------------------
    // Gap 6: shared context / accounting persistence (ba37a272)
    // ---------------------------------------------------------------------

    public function testSerializeKeepsSharedContextAndCumulativeAccounting(): void
    {
        $graph = GraphBuilder::create()
            ->addNode("router", $this->orchestrator("router", "route"))
            ->addNode("writer", $this->orchestrator("writer", "draft"))
            ->sharedContext(new SharedContext(["seed" => "value"]))
            ->addEdge("router", "writer")
            ->build();

        $result = $graph->run("write");
        $state = $graph->serializeState($result);

        self::assertSame("value", $state["shared"]["seed"]);
        self::assertSame(
            "route",
            $state["shared"]["router"]["output"],
        );
        self::assertSame("draft", $state["shared"]["writer"]["output"]);
        self::assertArrayHasKey("accumulatedUsage", $state);
        self::assertArrayHasKey("accumulatedMetrics", $state);
        self::assertArrayHasKey("executionCount", $state);
        self::assertArrayHasKey("executionTime", $state);
    }

    public function testSerializeDeserializeSerializePreservesCumulativeState(): void
    {
        $graph = GraphBuilder::create()
            ->addNode("router", $this->orchestrator("router", "route"))
            ->addNode("writer", $this->orchestrator("writer", "draft"))
            ->addEdge("router", "writer")
            ->build();

        $graph->deserializeState([
            "type" => "graph",
            "id" => "graph",
            "status" => "executing",
            "completedNodeIds" => [],
            "failedNodeIds" => [],
            "interruptedNodeIds" => [],
            "nodeResults" => [],
            "readyNodeIds" => ["router"],
            "nextNodesToExecute" => ["router"],
            "path" => [],
            "shared" => [],
            "accumulatedUsage" => [
                "inputTokens" => 11,
                "outputTokens" => 22,
                "totalTokens" => 33,
            ],
            "accumulatedMetrics" => ["latencyMs" => 44.0],
            "executionCount" => 3,
            "executionTime" => 555,
        ]);

        $first = $graph->serializeState();
        $graph->deserializeState($first);
        $second = $graph->serializeState();

        self::assertSame(
            $first["accumulatedUsage"],
            $second["accumulatedUsage"],
        );
        self::assertSame(
            $first["accumulatedMetrics"],
            $second["accumulatedMetrics"],
        );
        self::assertSame($first["executionCount"], $second["executionCount"]);
        self::assertSame($first["executionTime"], $second["executionTime"]);
    }

    public function testDeserializedAccumulatedUsageSurvivesIntoResult(): void
    {
        $restored = $this->orchestrator("router", "restored run");

        $graph = GraphBuilder::create()
            ->addNode("router", $restored)
            ->build();

        $graph->deserializeState([
            "type" => "graph",
            "id" => "graph",
            "status" => "executing",
            "readyNodeIds" => ["router"],
            "nextNodesToExecute" => ["router"],
            "accumulatedUsage" => ["inputTokens" => 7, "outputTokens" => 8],
            "executionCount" => 2,
            "executionTime" => 100,
        ]);

        $result = $graph->run("continue");

        // Restored accounting is the baseline the resumed run accumulates onto.
        self::assertGreaterThanOrEqual(2, $result->executionCount);
        self::assertSame(7, $result->accumulatedUsage()->inputTokens);
        self::assertGreaterThanOrEqual(100, $result->executionTime);
    }

    public function testSharedContextIsRestoredIntoResumedRun(): void
    {
        $restoredWriter = $this->orchestrator("writer", "draft complete");

        $graph = GraphBuilder::create()
            ->addNode("router", $this->orchestrator("router", "route"))
            ->addNode("writer", $restoredWriter)
            ->addEdge("router", "writer")
            ->build();

        $graph->deserializeState([
            "type" => "graph",
            "id" => "graph",
            "status" => "executing",
            "readyNodeIds" => ["writer"],
            "nextNodesToExecute" => ["writer"],
            "shared" => ["router" => ["output" => "route"]],
        ]);

        $result = $graph->run("ignored");

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame("route", $result->shared()->getFrom("router", "output"));
        self::assertSame(
            "draft complete",
            $result->shared()->getFrom("writer", "output"),
        );
    }

    // ---------------------------------------------------------------------
    // Gap 7: cached token accumulation (606e1b84)
    // ---------------------------------------------------------------------

    public function testCachedTokenCountersAreSummedAcrossNodes(): void
    {
        $left = new Agent(
            new AgentConfig(
                model: GraphParityFixtures::usageModel(
                    "left done",
                    new Usage(
                        inputTokens: 10,
                        outputTokens: 20,
                        cacheReadInputTokens: 5,
                        cacheWriteInputTokens: 3,
                    ),
                ),
                name: "left",
                id: "left",
            ),
        );
        $right = new Agent(
            new AgentConfig(
                model: GraphParityFixtures::usageModel(
                    "right done",
                    new Usage(
                        inputTokens: 15,
                        outputTokens: 25,
                        cacheReadInputTokens: 7,
                        cacheWriteInputTokens: 4,
                    ),
                ),
                name: "right",
                id: "right",
            ),
        );
        // Zero-usage join so the totals below reflect the two branches only.
        $join = $this->usageAgent("join", "joined");

        $graph = GraphBuilder::create()
            ->addNode("left", $left)
            ->addNode("right", $right)
            ->addNode("join", $join)
            ->startAt("left")
            ->entryPoint("right")
            ->addEdge("left", "join")
            ->addEdge("right", "join")
            ->build();

        $result = $graph->run("cache accounting");
        $usage = $result->accumulatedUsage();

        self::assertSame(25, $usage->inputTokens);
        self::assertSame(45, $usage->outputTokens);
        self::assertSame(12, $usage->cacheReadInputTokens);
        self::assertSame(7, $usage->cacheWriteInputTokens);

        // The cache counters survive serialization alongside the plain totals.
        $serialized = $usage->toArray();
        self::assertSame(12, $serialized["cacheReadInputTokens"]);
        self::assertSame(7, $serialized["cacheWriteInputTokens"]);
    }

    public function testNodesWithoutCacheCountersDoNotMaterializeThem(): void
    {
        $left = new Agent(
            new AgentConfig(
                model: GraphParityFixtures::usageModel(
                    "left done",
                    new Usage(inputTokens: 10, outputTokens: 20),
                ),
                name: "left",
                id: "left",
            ),
        );
        $right = new Agent(
            new AgentConfig(
                model: GraphParityFixtures::usageModel(
                    "right done",
                    new Usage(inputTokens: 15, outputTokens: 25),
                ),
                name: "right",
                id: "right",
            ),
        );
        $join = $this->usageAgent("join", "joined");

        $graph = GraphBuilder::create()
            ->addNode("left", $left)
            ->addNode("right", $right)
            ->addNode("join", $join)
            ->startAt("left")
            ->entryPoint("right")
            ->addEdge("left", "join")
            ->addEdge("right", "join")
            ->build();

        $result = $graph->run("no cache accounting");

        self::assertSame(25, $result->accumulatedUsage()->inputTokens);
        self::assertNull($result->accumulatedUsage()->cacheReadInputTokens);
        self::assertNull($result->accumulatedUsage()->cacheWriteInputTokens);
        self::assertArrayNotHasKey(
            "cacheReadInputTokens",
            $result->accumulatedUsage()->toArray(),
        );
    }

    public function testAccumulateUsageSumsCacheCountersOnlyWhenReported(): void
    {
        $target = new Usage(
            inputTokens: 10,
            outputTokens: 20,
            cacheReadInputTokens: 5,
        );

        $accumulated = ExecutionSupport::accumulateUsage(
            $target,
            new Usage(inputTokens: 1, outputTokens: 2),
        );

        self::assertSame(5, $accumulated->cacheReadInputTokens);
        self::assertNull($accumulated->cacheWriteInputTokens);
    }

    public function testAccumulatedLatencySumsAcrossNodes(): void
    {
        $left = new Agent(
            new AgentConfig(
                model: GraphParityFixtures::usageModel(
                    "left done",
                    new Usage(inputTokens: 1, outputTokens: 1),
                ),
                name: "left",
                id: "left",
            ),
        );
        $right = new Agent(
            new AgentConfig(
                model: GraphParityFixtures::usageModel(
                    "right done",
                    new Usage(inputTokens: 1, outputTokens: 1),
                ),
                name: "right",
                id: "right",
            ),
        );

        $graph = GraphBuilder::create()
            ->addNode("left", $left)
            ->addNode("right", $right)
            ->startAt("left")
            ->entryPoint("right")
            ->build();

        $result = $graph->run("latency");

        // Each node contributes 20ms of scripted latency.
        self::assertSame(40.0, $result->accumulatedMetrics()->latencyMs);
    }

    // ---------------------------------------------------------------------
    // Gap 8: finalize-before-yield (3d4cf9a1)
    // ---------------------------------------------------------------------

    public function testAfterInvocationEventPrecedesTerminalResultEvent(): void
    {
        $graph = GraphBuilder::create()
            ->addNode("router", $this->agent("router", "route"))
            ->addNode("writer", $this->agent("writer", "draft"))
            ->addEdge("router", "writer")
            ->build();

        $order = [];
        $graph->addHook("*", static function (
            MultiAgentEvent $event,
        ) use (&$order): void {
            if (
                $event->type === "multiAgentAfterInvocation" ||
                $event->type === "multiAgentResult"
            ) {
                $order[] = $event->type;
            }
        });

        $result = $graph->run("finalize order");

        self::assertSame(
            ["multiAgentAfterInvocation", "multiAgentResult"],
            $order,
        );

        // The committed execution time is folded in before the result is built.
        self::assertGreaterThanOrEqual(0, $result->executionTime);
    }

    public function testAfterInvocationEventFiresExactlyOnceOnCompletion(): void
    {
        $graph = GraphBuilder::create()
            ->addNode("only", $this->agent("only", "done"))
            ->build();

        $afterEvents = [];
        $graph->addHook("multiAgentAfterInvocation", static function (
            MultiAgentEvent $event,
        ) use (&$afterEvents): void {
            $afterEvents[] = $event->data;
        });

        $graph->run("once");

        self::assertCount(1, $afterEvents);
        self::assertSame("completed", $afterEvents[0]["status"]);
    }

    public function testAfterInvocationEventFiresExactlyOnceOnFailure(): void
    {
        $graph = GraphBuilder::create()
            ->addNode("only", $this->failingAgent("only", "boom"))
            ->build();

        $afterEvents = [];
        $graph->addHook("multiAgentAfterInvocation", static function (
            MultiAgentEvent $event,
        ) use (&$afterEvents): void {
            $afterEvents[] = $event->data;
        });

        $result = $graph->run("fail");

        self::assertSame(MultiAgentStatus::Failed, $result->status());
        self::assertCount(1, $afterEvents);
        self::assertSame("failed", $afterEvents[0]["status"]);
    }

    public function testResultEventCarriesFinalizedExecutionTime(): void
    {
        $graph = GraphBuilder::create()
            ->addNode("only", $this->agent("only", "done"))
            ->build();

        $observed = null;
        $graph->addHook("multiAgentResult", static function (
            MultiAgentEvent $event,
        ) use (&$observed): void {
            $result = $event->data["result"];
            if ($result instanceof GraphRunResult) {
                $observed = $result->executionTime;
            }
        });

        $result = $graph->run("execution time");

        self::assertNotNull($observed);
        self::assertSame($result->executionTime, $observed);
    }

    // ---------------------------------------------------------------------
    // Supporting helpers
    // ---------------------------------------------------------------------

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

    private function failingAgent(string $id, string $text): Agent
    {
        return new Agent(
            new AgentConfig(
                model: GraphParityFixtures::failingModel($text),
                name: $id,
                id: $id,
            ),
        );
    }

    private function usageAgent(string $id, string $text): Agent
    {
        return new Agent(
            new AgentConfig(
                model: GraphParityFixtures::usageModel(
                    $text,
                    new Usage(0, 0),
                ),
                name: $id,
                id: $id,
            ),
        );
    }

    private function orchestrator(
        string $id,
        string $text,
    ): PersistentFakeOrchestrator {
        return new PersistentFakeOrchestrator($id, $text);
    }

    private function placeholderNodeResult(string $nodeId): GraphNodeResult
    {
        return new GraphNodeResult(
            nodeId: $nodeId,
            agent: $this->orchestrator($nodeId, ""),
            result: ExecutionSupport::syntheticAgentResult(""),
            status: MultiAgentStatus::Pending,
        );
    }

    /**
     * Build a run result with explicit per-node statuses, for resume scenarios
     * that cannot be produced by letting the graph run to completion.
     *
     * @param list<array{0: string, 1: MultiAgentStatus, 2: string}> $entries
     */
    private function resultWithStatuses(array $entries): GraphRunResult
    {
        $steps = [];
        $agents = [];
        foreach ($entries as [$nodeId, $status, $text]) {
            $agent = $this->orchestrator($nodeId, $text);
            $agents[$nodeId] = $agent;
            $steps[] = new GraphNodeResult(
                nodeId: $nodeId,
                agent: $agent,
                result: ExecutionSupport::syntheticAgentResult(
                    $text,
                    $status,
                ),
                status: $status,
            );
        }

        if ($steps === []) {
            throw new \InvalidArgumentException(
                "At least one node result is required.",
            );
        }

        return new GraphRunResult(
            steps: $steps,
            status: MultiAgentStatus::Interrupted,
        );
    }
}
