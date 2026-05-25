<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\A2A\A2AAgent;
use Strands\A2A\AgentExecutor;
use Strands\A2A\Server;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\AgentEvent;
use Strands\Agent\InvokeOptions;
use Strands\Messages\TextBlock;
use Strands\Messages\StopReason;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class A2AAgentExtraCoverageTest extends TestCase
{
    public function testLocalA2AAgentBuildsCardAndStreamsAgentEvents(): void
    {
        $worker = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text("hello world")]),
            id: "worker",
            name: "Local Worker",
            description: "Handles local tasks.",
        ));
        $agent = new A2AAgent(
            new Server([new AgentExecutor($worker)]),
            "worker",
            "Local Worker",
            "Handles local tasks.",
        );

        $card = $agent->agentCard();
        $stream = $agent->stream(new TextBlock("start"), new InvokeOptions(
            invocationState: ["trace" => "seed"],
        ));
        $events = iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertSame("worker", $agent->id());
        self::assertSame("Local Worker", $card->name);
        self::assertSame("Handles local tasks.", $card->description);
        self::assertSame("local", $card->version);
        self::assertSame(["text/plain"], $card->defaultInputModes);
        self::assertSame(["text/plain"], $card->defaultOutputModes);
        self::assertNotEmpty($events);
        self::assertContainsOnlyInstancesOf(AgentEvent::class, $events);
        self::assertSame("a2a_stream", $events[0]->type);
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame("hello world", $result->text());
        self::assertSame(["trace" => "seed"], $result->invocationState);
    }

    public function testLocalA2AAgentRejectsEmptyExecutorId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "A2A agent executor id must be a non-empty string.",
        );

        new A2AAgent(new Server(), "");
    }
}
