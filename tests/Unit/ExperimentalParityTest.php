<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Experimental\AgentConfigLoader;
use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Experimental\Bidi\IO\BidiAudioIO;
use Strands\Experimental\Bidi\IO\BidiTextIO;
use Strands\Experimental\Bidi\Models\BidiModelTimeoutException;
use Strands\Experimental\Bidi\Models\ReplayBidiModel;
use Strands\Experimental\Bidi\Tools\StopConversationTool;
use Strands\Experimental\Bidi\Types\BidiAudioStreamEvent;
use Strands\Experimental\Bidi\Types\BidiConnectionCloseEvent;
use Strands\Experimental\Bidi\Types\BidiConnectionRestartEvent;
use Strands\Experimental\Bidi\Types\BidiConnectionStartEvent;
use Strands\Experimental\Bidi\Types\BidiEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiTextInputEvent;
use Strands\Experimental\Bidi\Types\BidiTranscriptStreamEvent;
use Strands\Experimental\Bidi\Types\BidiInterruptionEvent as BidiStreamInterruptionEvent;
use Strands\Experimental\Checkpoint\Checkpoint;
use Strands\Experimental\Checkpoint\CheckpointManager;
use Strands\Experimental\Checkpoint\CheckpointPosition;
use Strands\Experimental\Hooks\BidiAgentInitializedEvent;
use Strands\Experimental\Hooks\BidiInterruptionEvent as BidiHookInterruptionEvent;
use Strands\Experimental\Hooks\BidiMessageAddedEvent;
use Strands\Experimental\Hooks\MultiAgent\AfterNodeCallEvent;
use Strands\Experimental\Steering\ContextProviders\LedgerProvider;
use Strands\Experimental\Steering\Core\SteeringAction;
use Strands\Experimental\Steering\Core\SteeringContext;
use Strands\Experimental\Steering\Handlers\Llm\LlmHandler;
use Strands\Experimental\Steering\Handlers\Llm\Mappers;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class ExperimentalParityTest extends TestCase
{
    public function testAgentConfigLoaderLoadsArrayAndFile(): void
    {
        $loader = new AgentConfigLoader();
        $definition = $loader->load([
            "name" => "Researcher",
            "model" => "test-model",
            "prompt" => "Stay concise.",
            "tools" => ["calculator"],
        ]);

        self::assertSame("Researcher", $definition->name);
        self::assertSame("test-model", $definition->model);
        self::assertSame("Stay concise.", $definition->prompt);
        self::assertSame(["calculator"], $definition->tools);
        self::assertFalse(AgentConfigLoader::schema()["additionalProperties"]);

        $file = tempnam(sys_get_temp_dir(), "strands-agent-config-");
        self::assertIsString($file);
        file_put_contents(
            $file,
            json_encode(["name" => "From file"], JSON_THROW_ON_ERROR),
        );
        try {
            $fromFile = $loader->load("file://" . $file);
        } finally {
            unlink($file);
        }

        self::assertSame("From file", $fromFile->name);

        $agentConfig = $loader->toAgentConfig(
            $definition,
            new ScriptedModel([Events::text("ok")]),
            [StopConversationTool::create()],
            ["id" => "configured"],
        );

        self::assertSame("configured", $agentConfig->id);
        self::assertSame("Researcher", $agentConfig->name);
        self::assertSame("Stay concise.", $agentConfig->systemPrompt);
        self::assertCount(1, $agentConfig->tools);
    }

    public function testAgentConfigLoaderRejectsUnknownKeys(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("unknown property");

        new AgentConfigLoader()->load(["unknown" => true]);
    }

    public function testCheckpointRoundTripsAndManagerPersists(): void
    {
        $checkpoint = new Checkpoint(
            position: CheckpointPosition::AfterModel,
            cycleIndex: 2,
            snapshot: ["messages" => []],
            appData: ["workflow" => "wf-1"],
        );

        $roundTrip = Checkpoint::fromArray($checkpoint->toArray());
        self::assertSame(CheckpointPosition::AfterModel, $roundTrip->position);
        self::assertSame(2, $roundTrip->cycleIndex);
        self::assertSame(["workflow" => "wf-1"], $roundTrip->appData);

        $manager = new CheckpointManager();
        $id = $manager->save($checkpoint, "cp-1");

        self::assertSame("cp-1", $id);
        self::assertSame(["cp-1"], $manager->list());
        self::assertSame($checkpoint, $manager->load("cp-1"));
        self::assertSame($checkpoint, $manager->latest());
    }

    public function testBidiEventsAgentLoopAndHooksAreFunctional(): void
    {
        $initialized = false;
        $model = new ReplayBidiModel([
            new BidiConnectionStartEvent("connection-1", "fake-bidi"),
            new BidiTranscriptStreamEvent(
                ["text" => "Hello"],
                "Hello",
                "assistant",
                true,
            ),
            new BidiStreamInterruptionEvent("user_speech", "response-1"),
            new BidiConnectionCloseEvent("connection-1", "user_request"),
        ]);
        $agent = new BidiAgent(
            model: $model,
            systemPrompt: "You are live.",
            hooks: [
                BidiAgentInitializedEvent::class => static function () use (
                    &$initialized,
                ): void {
                    $initialized = true;
                },
            ],
        );

        $messageTexts = [];
        $interruptions = [];
        $agent->addHook(BidiMessageAddedEvent::class, static function (
            BidiMessageAddedEvent $event,
        ) use (&$messageTexts): void {
            $messageTexts[] = $event->message->text();
        });
        $agent->addHook(BidiHookInterruptionEvent::class, static function (
            BidiHookInterruptionEvent $event,
        ) use (&$interruptions): void {
            $interruptions[] = $event->reason;
        });

        $agent->start(["user_id" => "user-1"]);
        $agent->send([
            "type" => "bidi_text_input",
            "text" => "Hi",
            "role" => "user",
        ]);
        $events = iterator_to_array($agent->receive(), false);
        $agent->stop();

        self::assertTrue($initialized);
        self::assertSame(1, $model->startCalls);
        self::assertSame(1, $model->stopCalls);
        self::assertInstanceOf(BidiTextInputEvent::class, $model->sent[0]);
        self::assertSame(["Hi", "Hello"], $messageTexts);
        self::assertSame(["user_speech"], $interruptions);
        self::assertSame(
            [
                "bidi_connection_start",
                "bidi_transcript_stream",
                "bidi_interruption",
                "bidi_connection_close",
            ],
            array_map(
                static fn(BidiOutputEvent $event): string => $event->type(),
                $events,
            ),
        );
        self::assertSame("Hello", $agent->messages()[1]->text());
    }

    public function testBidiLoopRestartsModelOnTimeoutEvent(): void
    {
        $model = new ReplayBidiModel([
            new BidiModelTimeoutException("connection timeout", [
                "resume" => true,
            ]),
            new BidiConnectionCloseEvent("connection-2", "user_request"),
        ]);
        $agent = new BidiAgent($model);

        $agent->start();
        $events = iterator_to_array($agent->receive(), false);
        $agent->stop();

        self::assertInstanceOf(BidiConnectionRestartEvent::class, $events[0]);
        self::assertSame(2, $model->startCalls);
        self::assertSame(["resume" => true], $model->lastStartOptions);
    }

    public function testBidiIoAndStopToolAreDeterministic(): void
    {
        $textIo = new BidiTextIO([" hello "]);
        $input = $textIo->input();
        $event = $input->read();
        self::assertInstanceOf(BidiTextInputEvent::class, $event);
        self::assertSame("hello", $event->text);
        self::assertNull($input->read());

        $output = $textIo->output();
        $output->write(
            new BidiTranscriptStreamEvent([], "draft", "assistant", false),
        );
        $output->write(
            new BidiTranscriptStreamEvent([], "final", "assistant", true),
        );
        $output->write(
            new BidiConnectionCloseEvent("connection-3", "user_request"),
        );
        self::assertSame(
            [
                "Preview: draft",
                "final",
                "user requested connection close using the stop tool.",
            ],
            $output->lines(),
        );

        $audioIo = new BidiAudioIO();
        $audioAgent = new BidiAgent(new ReplayBidiModel([]));
        $audioInput = $audioIo->input();
        $audioInput->appendRaw("abc");
        $audioInput->start($audioAgent);
        $audioEvent = $audioInput->read();
        self::assertNotNull($audioEvent);
        self::assertSame(base64_encode("abc"), $audioEvent->audio);

        $audioOutput = $audioIo->output();
        $audioOutput->start($audioAgent);
        $audioOutput->write(
            new BidiAudioStreamEvent(base64_encode("xyz"), "pcm", 24000, 1),
        );
        self::assertSame("xyz", $audioOutput->readRaw());

        self::assertSame(
            "stop_conversation",
            StopConversationTool::create()->name(),
        );
    }

    public function testBidiEventFactoryAndExperimentalPlaceholders(): void
    {
        $event = BidiEvent::fromArray([
            "type" => "bidi_text_input",
            "text" => "Hello",
        ]);

        self::assertInstanceOf(BidiTextInputEvent::class, $event);
        self::assertSame(
            ["type" => "bidi_text_input", "text" => "Hello", "role" => "user"],
            $event->toArray(),
        );

        $nodeEvent = new AfterNodeCallEvent(new \stdClass(), "node-1", "done");
        self::assertSame("node-1", $nodeEvent->nodeId);
        self::assertTrue($nodeEvent->shouldReverseCallbacks());
    }

    public function testSteeringPlaceholdersMapToVendedSteering(): void
    {
        $context = new SteeringContext(["goal" => "short"]);
        $ledger = new LedgerProvider();
        $ledger->record("selected concise mode", ["score" => 1]);
        $ledger->provide($context);

        $handler = new LlmHandler(
            static fn(
                SteeringContext $context,
            ): SteeringAction => new SteeringAction(
                name: "be_concise",
                guidance: "Keep responses brief.",
                metadata: ["goal" => $context->get("goal")],
            ),
        );

        $actions = $handler->handle($context);
        $steering = Mappers::actionsToSteering($actions, $context);

        self::assertSame("short", $context->get("goal"));
        self::assertSame("be_concise", $actions[0]->name);
        self::assertStringContainsString(
            "Keep responses brief.",
            $steering->guidance(),
        );
        self::assertSame($ledger->entries(), $context->get("ledger"));
    }
}
