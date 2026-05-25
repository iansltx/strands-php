<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\MultiAgent\GraphBuilder;
use Strands\MultiAgent\MultiAgentEvent;
use Strands\MultiAgent\MultiAgentStatus;
use Strands\MultiAgent\SharedContext;
use Strands\MultiAgent\Swarm;
use Strands\MultiAgent\SwarmContext;
use Strands\MultiAgent\SwarmHandoff;
use Strands\MultiAgent\SwarmMemberResult;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class MultiAgentAdvancedParityTest extends TestCase
{
    public function testGraphStreamsEventsAndExposesHookAndSessionPlaceholders(): void
    {
        $router = $this->agent("router", "route:writer");
        $writer = $this->agent("writer", "draft complete");
        $hookedTypes = [];

        $graph = GraphBuilder::create()
            ->addNode("router", $router)
            ->addNode("writer", $writer)
            ->addEdge("router", "writer")
            ->build();
        $graph->addHook("*", static function (MultiAgentEvent $event) use (
            &$hookedTypes,
        ): void {
            $hookedTypes[] = $event->type;
        });

        $stream = $graph->stream("build a feature");
        $events = iterator_to_array($stream, false);
        $result = $stream->getReturn();
        $eventTypes = array_map(
            static fn(object $event): string => $event instanceof
            MultiAgentEvent
                ? $event->type
                : $event::class,
            $events,
        );

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(["router", "writer"], $result->path());
        self::assertContains("multiAgentNodeStart", $eventTypes);
        self::assertContains("multiAgentNodeStream", $eventTypes);
        self::assertContains("multiAgentHandoff", $eventTypes);
        self::assertContains("multiAgentResult", $eventTypes);
        self::assertContains("multiAgentAfterInvocation", $hookedTypes);

        $serialized = $graph->serializeState($result);
        self::assertSame("graph", $serialized["type"]);
        self::assertSame("completed", $serialized["status"]);
        self::assertSame(["router", "writer"], $serialized["path"]);
        $graph->deserializeState($serialized);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSwarmInjectedCoordinationToolsUpdateSharedContextAndHandoff(): void
    {
        ini_set("memory_limit", "1024M");

        $alpha = new Agent(
            new AgentConfig(
                model: new ScriptedModel([
                    Events::toolUse(
                        "share_context",
                        "ctx-1",
                        '{"key":"finding","value":"alpha note"}',
                    ),
                    Events::toolUse(
                        "handoff_to_agent",
                        "handoff-1",
                        '{"agent_name":"beta","message":"please continue","context":{"handoff_fact":"tool fact"}}',
                    ),
                    Events::text("alpha done"),
                ]),
                name: "alpha",
                id: "alpha",
            ),
        );
        $beta = $this->agent("beta", "beta done");
        $swarm = new Swarm(
            ["alpha" => $alpha, "beta" => $beta],
            entryMemberId: "alpha",
        );

        $result = $swarm->run("coordinate this");

        self::assertSame(MultiAgentStatus::Completed, $result->status());
        self::assertSame(["alpha", "beta"], $result->path());
        self::assertSame("tool", $result->handoffs[0]->metadata["source"]);
        self::assertSame(
            "alpha note",
            $result->shared()->getFrom("alpha", "finding"),
        );
        self::assertSame(
            "tool fact",
            $result->shared()->getFrom("alpha", "handoff_fact"),
        );
        self::assertStringContainsString(
            "please continue",
            $beta->messages()[0]->text(),
        );
        self::assertStringContainsString(
            "alpha note",
            $beta->messages()[0]->text(),
        );
        self::assertStringContainsString(
            "tool fact",
            $beta->messages()[0]->text(),
        );
    }

    public function testSwarmDetectsRepetitiveHandoffsAndCanResetRevisitedAgents(): void
    {
        $alpha = $this->agent("alpha", "alpha result");
        $beta = $this->agent("beta", "beta result");
        $swarm = new Swarm(
            ["alpha" => $alpha, "beta" => $beta],
            entryMemberId: "alpha",
            maxSteps: 10,
            handoffDecider: static function (
                SwarmMemberResult $_result,
                SwarmContext $context,
            ): SwarmHandoff {
                $target =
                    $context->currentMemberId === "alpha" ? "beta" : "alpha";

                return new SwarmHandoff(
                    fromMemberId: $context->currentMemberId,
                    toMemberId: $target,
                    message: "continue",
                );
            },
            resetOnRevisit: true,
            repetitiveHandoffDetectionWindow: 4,
            repetitiveHandoffMinUniqueMembers: 3,
        );

        $result = $swarm->run("loop");

        self::assertSame(MultiAgentStatus::Failed, $result->status());
        self::assertSame(["alpha", "beta", "alpha", "beta"], $result->path());
        self::assertStringContainsString(
            "Repetitive handoff detected",
            (string) $result->failureReason(),
        );
        self::assertCount(2, $alpha->messages());
        self::assertCount(2, $beta->messages());
    }

    public function testGraphNodeTimeoutProducesFailedResult(): void
    {
        $slow = $this->sleepingAgent("slow", "slow output", 20_000);
        $graph = GraphBuilder::create()
            ->addNode("slow", $slow)
            ->nodeTimeout(0.001)
            ->build();

        $result = $graph->run("timeout please");

        self::assertSame(MultiAgentStatus::Failed, $result->status());
        self::assertSame(["slow"], $result->path());
        self::assertStringContainsString(
            "timed out",
            (string) $result->failureReason(),
        );
    }

    public function testSharedContextApisValidateAndExposeNamespacedValues(): void
    {
        $context = new SharedContext(["seed" => "value"]);
        $context->addContext("alpha", "finding", ["score" => 1]);
        $context->set("global", true);

        self::assertSame("value", $context->get("seed"));
        self::assertTrue($context->get("global"));
        self::assertTrue($context->hasIn("alpha", "finding"));
        self::assertSame(["score" => 1], $context->getFrom("alpha", "finding"));
        self::assertSame(
            ["finding" => ["score" => 1]],
            $context->forNamespace("alpha"),
        );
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

    private function sleepingAgent(
        string $id,
        string $text,
        int $microseconds,
    ): Agent {
        $model = new class ($text, $microseconds) extends Model {
            public function __construct(
                private readonly string $text,
                private readonly int $microseconds,
            ) {
                parent::__construct(["modelId" => "sleeping"]);
            }

            /**
             * @param list<Message> $messages
             * @return iterable<ModelStreamEvent>
             */
            public function stream(
                array $messages,
                ?StreamOptions $options = null,
            ): iterable {
                usleep($this->microseconds);
                yield from Events::text($this->text);
            }
        };

        return new Agent(new AgentConfig(model: $model, name: $id, id: $id));
    }
}
