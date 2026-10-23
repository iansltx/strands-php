<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Conversation\SummarizingConversationManager;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolRegistry;
use Strands\VendedPlugins\AgentSkills;
use Strands\VendedPlugins\ContextOffloader;
use Strands\VendedPlugins\InMemoryOffloadedContentStore;
use Strands\VendedPlugins\Skill;
use Strands\VendedPlugins\Steering;
use Strands\VendedPlugins\SteeringRule;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class ConversationInterruptVendedTest extends TestCase
{
    public function testSummarizingConversationManagerPrependsSummaryAndPersistsState(): void
    {
        $manager = new SummarizingConversationManager(2);
        $prepared = $manager->prepareMessages([
            Message::user("one"),
            Message::assistant("two"),
            Message::user("three"),
            Message::assistant("four"),
        ]);

        self::assertCount(3, $prepared);
        self::assertStringContainsString(
            "Conversation summary so far:",
            $prepared[0]->text(),
        );
        self::assertStringContainsString("one", $manager->summary());

        $other = new SummarizingConversationManager(2);
        $other->importState($manager->exportState());
        self::assertSame($manager->summary(), $other->summary());
    }

    public function testAgentCancellationStopsCurrentStream(): void
    {
        $agent = new Agent(
            new AgentConfig(new ScriptedModel([Events::text("hello")])),
        );
        $stream = $agent->stream("hi");
        $stream->current();
        $agent->cancel();
        self::assertTrue($agent->isCancelled());
        foreach ($stream as $_) {
        }

        self::assertFalse($agent->isCancelled());
        self::assertTrue($stream->getReturn()->cancelSignalSet);
        self::assertSame(
            \Strands\Messages\StopReason::Cancelled,
            $stream->getReturn()->stopReason,
        );
    }

    public function testInterruptExceptionCarriesInterruptPayload(): void
    {
        $interrupt = new Interrupt("id-1", "approval", ["reason" => "check"]);
        $exception = new InterruptException($interrupt);

        self::assertSame($interrupt, $exception->interrupt);
        self::assertSame(
            [
                "id" => "id-1",
                "name" => "approval",
                "reason" => ["reason" => "check"],
                "response" => null,
            ],
            $interrupt->jsonSerialize(),
        );
    }

    public function testAgentSkillsRenderSystemPrompt(): void
    {
        $skills = new AgentSkills([
            new Skill("math", "Do arithmetic", "Always show work."),
        ]);
        $skills->add(new Skill("tone", "Style", "Be concise."));

        self::assertCount(2, $skills->all());
        self::assertStringContainsString("# math", $skills->systemPrompt());
        self::assertStringContainsString(
            "Be concise.",
            $skills->systemPrompt(),
        );
    }

    public function testSteeringBuildsSystemPromptFromRulesAndContext(): void
    {
        $steering = new Steering(
            [
                new SteeringRule(
                    "tone",
                    "Keep responses calm.",
                    "before answering",
                ),
            ],
            ["customer" => ["tier" => "gold"]],
            "Workflow steering",
        );
        $steering->addRule(
            new SteeringRule("tools", "Use tools before guessing."),
        );
        $steering->setContext("ticket_id", "case-42");

        $prompt = $steering->systemPrompt("Base instructions");

        self::assertStringContainsString("Base instructions", $prompt);
        self::assertStringContainsString("Workflow steering", $prompt);
        self::assertStringContainsString("tone", $prompt);
        self::assertStringContainsString("case-42", $prompt);
    }

    public function testContextOffloaderCreatesPreviewAndRetrievalTool(): void
    {
        $store = new InMemoryOffloadedContentStore();
        $offloader = new ContextOffloader(
            store: $store,
            maxResultTokens: 5,
            previewTokens: 3,
        );
        $model = new ScriptedModel([Events::text("unused")]);
        $result = new ToolResultBlock(
            toolUseId: "call-1",
            status: "success",
            content: [new TextBlock(str_repeat("abcdef", 20))],
        );

        $offloaded = $offloader->maybeOffload($result, $model);

        $preview = $offloaded->content[0];
        self::assertInstanceOf(TextBlock::class, $preview);
        self::assertStringContainsString(
            "Full content offloaded.",
            $preview->text,
        );
        preg_match("/Reference: ([a-f0-9]+)/", $preview->text, $matches);
        $reference = (string) ($matches[1] ?? "");
        self::assertNotSame("", $reference);
        self::assertNotNull($offloader->retrieve($reference));

        $registry = new ToolRegistry([$offloader]);
        $tool = $registry->get("retrieve_offloaded_content");
        self::assertNotNull($tool);

        $agent = new Agent(new AgentConfig($model));
        $generator = $tool->stream(
            new ToolContext(
                new ToolUseBlock("retrieve_offloaded_content", "tool-1", [
                    "reference" => $reference,
                ]),
                $agent,
                new StateStore(),
            ),
        );
        iterator_to_array($generator, false);
        $retrieved = $generator->getReturn();

        $block = $retrieved->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $block);
        self::assertSame(str_repeat("abcdef", 20), $block->text);
    }
}
