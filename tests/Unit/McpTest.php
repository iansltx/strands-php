<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpTool;
use Strands\Mcp\McpToolAdapter;
use Strands\Mcp\McpToolProvider;
use Strands\Mcp\TransportMcpClient;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\RecordingMcpTransport;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\ToolRegistry;

final class McpTest extends TestCase
{
    public function testTransportClientListsToolsAndCallsTool(): void
    {
        $transport = new RecordingMcpTransport([
            "tools/list" => [
                "tools" => [
                    [
                        "name" => "search",
                        "description" => "Search documentation.",
                        "inputSchema" => [
                            "type" => "object",
                            "required" => ["query"],
                            "properties" => [
                                "query" => ["type" => "string"],
                            ],
                        ],
                    ],
                ],
            ],
            "tools/call" => [
                "content" => [["type" => "text", "text" => "found php"]],
                "isError" => false,
            ],
        ]);
        $client = new TransportMcpClient(
            $transport,
            new McpClientConfig(serverName: "docs"),
        );

        $tools = $client->listTools();
        $result = $client->callTool("search", ["query" => "php"]);

        self::assertCount(1, $tools);
        self::assertSame("search", $tools[0]->name);
        self::assertSame("Search documentation.", $tools[0]->description);
        self::assertSame("tools/list", $transport->requests[0]["method"]);
        self::assertSame("tools/call", $transport->requests[1]["method"]);
        self::assertSame(
            ["name" => "search", "arguments" => ["query" => "php"]],
            $transport->requests[1]["params"],
        );

        $block = $result->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $block);
        self::assertSame("found php", $block->text);
    }

    public function testProviderRegistersAdaptersForAgentToolRegistry(): void
    {
        $transport = new RecordingMcpTransport([
            "tools/list" => [
                "tools" => [
                    [
                        "name" => "lookup",
                        "description" => "Looks up a value.",
                        "inputSchema" => [
                            "type" => "object",
                            "required" => ["key"],
                            "properties" => [
                                "key" => ["type" => "string"],
                            ],
                        ],
                    ],
                ],
            ],
            "tools/call" => [
                "content" => [["type" => "json", "json" => ["value" => 42]]],
                "isError" => false,
            ],
        ]);
        $client = new TransportMcpClient($transport);
        $provider = new McpToolProvider(
            $client,
            new McpClientConfig(toolNamePrefix: "mcp_"),
        );
        $registry = $provider->register(new ToolRegistry());

        $tool = $registry->get("mcp_lookup");
        self::assertInstanceOf(McpToolAdapter::class, $tool);
        self::assertSame("mcp_lookup", $tool->spec()->name);
        self::assertSame("Looks up a value.", $tool->description());

        $agent = new Agent(
            new AgentConfig(
                new ScriptedModel([Events::text("unused")]),
                tools: $registry->all(),
            ),
        );
        $result = $agent->callToolResult("mcp_lookup", ["key" => "answer"]);

        self::assertSame("success", $result->status);
        $block = $result->content[0] ?? null;
        self::assertInstanceOf(JsonBlock::class, $block);
        self::assertSame(["value" => 42], $block->json);
        self::assertSame("lookup", $transport->requests[1]["params"]["name"]);
    }

    public function testAdapterValidatesInputBeforeCallingRemoteTool(): void
    {
        $transport = new RecordingMcpTransport([
            "tools/call" => [
                "content" => [["type" => "text", "text" => "unreachable"]],
                "isError" => false,
            ],
        ]);
        $client = new TransportMcpClient($transport);
        $tool = McpToolAdapter::fromRemoteTool(
            $client,
            new McpTool("lookup", "Looks up a value.", [
                "type" => "object",
                "required" => ["key"],
                "properties" => [
                    "key" => ["type" => "string"],
                ],
            ]),
            new McpClientConfig(toolNamePrefix: "mcp_"),
        );
        $agent = new Agent(
            new AgentConfig(
                new ScriptedModel([Events::text("unused")]),
                tools: [$tool],
            ),
        );

        $result = $agent->callToolResult("mcp_lookup", []);

        self::assertSame("error", $result->status);
        $block = $result->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $block);
        self::assertStringContainsString(
            'Missing required property "key"',
            $block->text,
        );
        self::assertSame([], $transport->requests);
    }
}
