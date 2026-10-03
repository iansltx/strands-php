<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Exceptions\CheckpointException;
use Strands\Experimental\Checkpoint\Checkpoint;
use Strands\Experimental\Checkpoint\CheckpointPosition;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\StopReason;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;

final class UpstreamAgentCheckpointTest extends TestCase
{
    public function testToolCyclesPauseAtAfterModelThenAfterTools(): void
    {
        $runs = 0;
        $model = new ScriptedModel([
            Events::toolUse("lookup", "tool-1", "{}"),
            Events::text("done"),
        ]);
        $agent = new Agent(new AgentConfig(
            $model,
            tools: [$this->lookupTool($runs)],
            checkpointing: true,
        ));

        $paused = $agent->invoke("find it");

        $afterModel = $paused->checkpoint;
        self::assertInstanceOf(Checkpoint::class, $afterModel);
        self::assertSame(StopReason::Checkpoint, $paused->stopReason);
        self::assertSame(CheckpointPosition::AfterModel, $afterModel->position);
        self::assertSame(0, $afterModel->cycleIndex);
        self::assertSame(0, $runs);
        self::assertSame(1, $model->calls);
        self::assertCount(2, $agent->messages());

        $afterTools = $agent->invoke([
            "checkpointResume" => ["checkpoint" => $afterModel->toArray()],
        ]);
        $afterToolsCheckpoint = $afterTools->checkpoint;
        self::assertInstanceOf(Checkpoint::class, $afterToolsCheckpoint);

        self::assertSame(StopReason::Checkpoint, $afterTools->stopReason);
        self::assertSame(CheckpointPosition::AfterTools, $afterToolsCheckpoint->position);
        self::assertSame(0, $afterToolsCheckpoint->cycleIndex);
        self::assertSame(1, $runs);
        self::assertSame(1, $model->calls);

        $finished = $agent->invoke([
            "checkpointResume" => ["checkpoint" => $afterToolsCheckpoint->toArray()],
        ]);

        self::assertSame(StopReason::EndTurn, $finished->stopReason);
        self::assertNull($finished->checkpoint);
        self::assertSame("done", $finished->text());
        self::assertSame(2, $model->calls);
    }

    public function testATurnWithoutToolsDoesNotCheckpoint(): void
    {
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text("done")]),
            checkpointing: true,
        ));

        $result = $agent->invoke("hello");

        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertNull($result->checkpoint);
    }

    public function testCheckpointResumeRequiresCheckpointing(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text("done")])));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("checkpointing=False");
        $agent->invoke([
            "checkpointResume" => [
                "checkpoint" => (new Checkpoint(CheckpointPosition::AfterTools))->toArray(),
            ],
        ]);
    }

    public function testUnknownCheckpointFieldsAreIgnoredAndOldSchemasAreRejected(): void
    {
        $checkpoint = Checkpoint::fromArray([
            "position" => "after_tools",
            "cycle_index" => 4,
            "schema_version" => "1.0",
            "snapshot" => ["messages" => []],
        ]);
        self::assertSame(4, $checkpoint->cycleIndex);
        self::assertSame(CheckpointPosition::AfterTools, $checkpoint->position);

        $this->expectException(CheckpointException::class);
        Checkpoint::fromArray([
            "position" => "after_model",
            "schema_version" => "0.9",
        ]);
    }

    public function testInterruptDuringToolsSkipsTheAfterToolsCheckpoint(): void
    {
        $runs = 0;
        $model = new ScriptedModel([
            Events::toolUse("lookup", "tool-1", "{}"),
            Events::text("done"),
        ]);
        $agent = new Agent(new AgentConfig(
            $model,
            tools: [$this->lookupTool($runs)],
            checkpointing: true,
        ));
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(BeforeToolCallEvent::class, $event);
            if ($event->agent->interrupts() === []) {
                throw new InterruptException(new Interrupt("approval-1", "approval"));
            }
        });

        $paused = $agent->invoke("find it");
        self::assertSame(StopReason::Checkpoint, $paused->stopReason);

        $afterModel = $paused->checkpoint;
        self::assertInstanceOf(Checkpoint::class, $afterModel);
        $interrupted = $agent->invoke([
            "checkpointResume" => ["checkpoint" => $afterModel->toArray()],
        ]);
        self::assertSame(StopReason::Interrupt, $interrupted->stopReason);
        self::assertNull($interrupted->checkpoint);
        self::assertSame(0, $runs);

        $afterTools = $agent->resume(["approval-1" => true]);
        $afterToolsCheckpoint = $afterTools->checkpoint;
        self::assertInstanceOf(Checkpoint::class, $afterToolsCheckpoint);
        self::assertSame(StopReason::Checkpoint, $afterTools->stopReason);
        self::assertSame(CheckpointPosition::AfterTools, $afterToolsCheckpoint->position);
        self::assertSame(0, $afterToolsCheckpoint->cycleIndex);
        self::assertSame(1, $runs);
    }

    public function testCancellationBeatsAnAfterModelCheckpoint(): void
    {
        $runs = 0;
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::toolUse("lookup", "tool-1", "{}"), Events::text("done")]),
            tools: [$this->lookupTool($runs)],
            checkpointing: true,
        ));
        $agent->addHook(AfterModelCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(AfterModelCallEvent::class, $event);
            $event->agent->cancel();
        });

        $result = $agent->invoke("find it");

        self::assertSame(StopReason::Cancelled, $result->stopReason);
        self::assertNull($result->checkpoint);
        self::assertSame(0, $runs);
    }

    private function lookupTool(int &$runs): FunctionTool
    {
        return new FunctionTool(
            "lookup",
            "Look up a value.",
            ["type" => "object"],
            static function () use (&$runs): string {
                $runs++;

                return "found";
            },
        );
    }
}
