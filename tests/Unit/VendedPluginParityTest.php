<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\FunctionTool;
use Strands\VendedPlugins\ContextOffloader;
use Strands\VendedPlugins\InMemoryOffloadedContentStore;
use Strands\VendedPlugins\SteeringAction;
use Strands\VendedPlugins\SteeringContext;
use Strands\VendedPlugins\SteeringHandler;
use Strands\VendedPlugins\SteeringLedgerProvider;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class VendedPluginParityTest extends TestCase
{
    public function testContextOffloaderRuntimePluginWrapsToolsAndRegistersRetrievalTool(): void
    {
        $store = new InMemoryOffloadedContentStore();
        $offloader = new ContextOffloader(
            store: $store,
            maxResultTokens: 5,
            previewTokens: 1,
        );
        $tool = new FunctionTool(
            "large_output",
            "Return a large payload.",
            ["type" => "object"],
            static fn(): string => str_repeat("abcdef", 20),
        );
        $model = new ScriptedModel([
            Events::toolUse("large_output", "tool-1", "{}"),
            Events::text("done"),
        ]);
        $agent = new Agent(
            new AgentConfig(
                model: $model,
                tools: [$tool],
                plugins: [$offloader],
            ),
        );

        $result = $agent->invoke("go");

        self::assertSame("done", $result->text());
        self::assertNotNull(
            $agent->toolRegistry()->get("retrieve_offloaded_content"),
        );

        $toolResult = $agent->messages()[2]->content[0] ?? null;
        self::assertInstanceOf(ToolResultBlock::class, $toolResult);
        $preview = $toolResult->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $preview);
        self::assertStringContainsString(
            "[Offloaded: 1 blocks",
            $preview->text,
        );
        self::assertStringContainsString(
            "Full content offloaded.",
            $preview->text,
        );
        self::assertStringContainsString(
            "[Stored references:]",
            $preview->text,
        );

        preg_match("/Reference: ([a-f0-9]+)/", $preview->text, $matches);
        $reference = (string) ($matches[1] ?? "");
        self::assertNotSame("", $reference);

        $offloaded = $offloader->retrieve($reference);
        self::assertNotNull($offloaded);
        $blocks = $offloaded->blocks();
        self::assertCount(1, $blocks);
        self::assertInstanceOf(TextBlock::class, $blocks[0]);
        self::assertSame(str_repeat("abcdef", 20), $blocks[0]->text);
    }

    public function testContextOffloaderStoresBlocksIndividuallyWithPlaceholders(): void
    {
        $offloader = new ContextOffloader(
            store: new InMemoryOffloadedContentStore(),
            maxResultTokens: 10,
            previewTokens: 2,
        );
        $result = new ToolResultBlock(
            toolUseId: "tool-1",
            status: "success",
            content: [
                new TextBlock(str_repeat("alpha", 10)),
                new JsonBlock(["answer" => 42]),
                new ImageBlock("png", ["bytes" => "image-bytes"]),
            ],
        );

        $offloaded = $offloader->offload($result);

        $preview = $offloaded->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $preview);
        preg_match_all(
            "/Block reference: ([a-f0-9]+)/",
            $preview->text,
            $matches,
        );
        self::assertCount(3, $matches[1]);
        preg_match("/Reference: ([a-f0-9]+)/", $preview->text, $aggregateMatch);
        self::assertNotSame("", (string) ($aggregateMatch[1] ?? ""));
        self::assertStringContainsString("text/plain", $preview->text);
        self::assertStringContainsString("application/json", $preview->text);
        self::assertStringContainsString("image/png", $preview->text);

        $placeholder = $offloaded->content[1] ?? null;
        self::assertInstanceOf(TextBlock::class, $placeholder);
        self::assertStringContainsString("[image: png", $placeholder->text);
        self::assertStringContainsString(
            "ref: " . $matches[1][2],
            $placeholder->text,
        );

        $json = $offloader->retrieve($matches[1][1]);
        self::assertNotNull($json);
        $blocks = $json->blocks();
        self::assertInstanceOf(JsonBlock::class, $blocks[0] ?? null);
        self::assertSame(["answer" => 42], $blocks[0]->json);
    }

    public function testSteeringHandlerGuidesToolCallsAndTracksLedgerContext(): void
    {
        $executed = false;
        $times = [
            "2025-01-01T00:00:00+00:00",
            "2025-01-01T00:00:01+00:00",
            "2025-01-01T00:00:02+00:00",
        ];
        $clock = static function () use (&$times): string {
            return array_shift($times) ?? "2025-01-01T00:00:03+00:00";
        };
        $handler = new SteeringHandler(
            beforeTool: static function (
                Agent $_agent,
                ToolUseBlock $toolUse,
                SteeringContext $context,
            ): SteeringAction {
                $ledger = $context->get("ledger");
                self::assertIsArray($ledger);
                self::assertSame(
                    $toolUse->toolUseId,
                    $ledger["tool_calls"][0]["tool_use_id"] ?? null,
                );

                return SteeringAction::guide("Use a read-only lookup first.");
            },
            contextProviders: [new SteeringLedgerProvider($clock)],
        );
        $tool = new FunctionTool(
            "write_file",
            "Writes data.",
            ["type" => "object"],
            static function () use (&$executed): string {
                $executed = true;

                return "wrote";
            },
        );
        $model = new ScriptedModel([
            Events::toolUse("write_file", "tool-1", "{}"),
            Events::text("done"),
        ]);
        $agent = new Agent(
            new AgentConfig(model: $model, tools: [$tool], plugins: [$handler]),
        );

        $result = $agent->invoke("go");

        self::assertSame("done", $result->text());
        self::assertFalse($executed);

        $toolResult = $agent->messages()[2]->content[0] ?? null;
        self::assertInstanceOf(ToolResultBlock::class, $toolResult);
        self::assertSame("error", $toolResult->status);
        self::assertInstanceOf(
            TextBlock::class,
            $toolResult->content[0] ?? null,
        );
        self::assertStringContainsString(
            "Tool call cancelled. Use a read-only lookup first.",
            $toolResult->content[0]->text,
        );

        $ledger = $handler->context()->get("ledger");
        self::assertIsArray($ledger);
        self::assertSame("error", $ledger["tool_calls"][0]["status"] ?? null);
        self::assertSame(
            "2025-01-01T00:00:00+00:00",
            $ledger["session_start"] ?? null,
        );

        $state = $agent->appState->get("steering");
        self::assertIsArray($state);
        self::assertSame(
            SteeringAction::TYPE_GUIDE,
            $state["last_action"]["action"]["type"] ?? null,
        );
    }
}
