<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\A2A\A2AAgentCard;
use Strands\A2A\A2AContentPartAdapter;
use Strands\A2A\AgentExecutor;
use Strands\A2A\HttpRequest;
use Strands\A2A\Server;
use Strands\Agent\InvokeOptions;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\VideoBlock;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelContentBlockStartEvent;
use Strands\Models\ModelContentBlockStopEvent;
use Strands\Models\ModelMessageStartEvent;
use Strands\Models\ModelMessageStopEvent;
use Strands\Models\ModelStreamEvent;
use Strands\Support\Json;
use Strands\Tests\Fixtures\A2A\A2AProtocolFakeAgent;
use Strands\Tests\Fixtures\Events;

final class A2AServerProtocolParityTest extends TestCase
{
    public function testContentPartAdaptersConvertTextJsonAndMediaParts(): void
    {
        $parts = [
            ["kind" => "text", "text" => "Hello"],
            ["kind" => "data", "data" => ["count" => 2]],
            [
                "kind" => "file",
                "file" => [
                    "bytes" => base64_encode("png-bytes"),
                    "mimeType" => "image/png",
                ],
            ],
            [
                "kind" => "file",
                "file" => [
                    "bytes" => base64_encode("pdf-bytes"),
                    "mimeType" => "application/pdf",
                    "name" => "guide.pdf",
                ],
            ],
            [
                "kind" => "file",
                "file" => [
                    "bytes" => base64_encode("mp4-bytes"),
                    "mimeType" => "video/mp4",
                ],
            ],
        ];

        $blocks = A2AContentPartAdapter::partsToContentBlocks($parts);

        self::assertCount(5, $blocks);
        self::assertInstanceOf(TextBlock::class, $blocks[0]);
        self::assertInstanceOf(JsonBlock::class, $blocks[1]);
        self::assertInstanceOf(ImageBlock::class, $blocks[2]);
        self::assertInstanceOf(DocumentBlock::class, $blocks[3]);
        self::assertInstanceOf(VideoBlock::class, $blocks[4]);
        self::assertSame("png-bytes", $blocks[2]->source["bytes"] ?? null);
        self::assertSame("guide", $blocks[3]->name);
        self::assertSame("mp4-bytes", $blocks[4]->source["bytes"] ?? null);

        $roundTrip = A2AContentPartAdapter::contentBlocksToParts($blocks);

        self::assertSame(["kind" => "text", "text" => "Hello"], $roundTrip[0]);
        self::assertSame(
            ["kind" => "data", "data" => ["count" => 2]],
            $roundTrip[1],
        );
        self::assertSame("image/png", $roundTrip[2]["file"]["mimeType"]);
        self::assertSame(
            base64_encode("png-bytes"),
            $roundTrip[2]["file"]["bytes"],
        );
        self::assertSame("application/pdf", $roundTrip[3]["file"]["mimeType"]);
        self::assertSame("guide", $roundTrip[3]["file"]["name"]);
        self::assertSame("video/mp4", $roundTrip[4]["file"]["mimeType"]);
    }

    public function testHttpHandlerServesAgentCardAndSendEndpoint(): void
    {
        $worker = $this->agent("worker", Events::text("route ready"));
        $server = new Server([new AgentExecutor($worker)]);
        $handler = $server->httpHandler($this->agentCard());

        $cardResponse = $handler->handle(
            new HttpRequest("GET", "/.well-known/agent-card.json"),
        );
        $card = Json::decodeObject($cardResponse->body);

        self::assertSame(200, $cardResponse->statusCode);
        self::assertSame("Route Planner", $card["name"]);
        self::assertTrue($card["capabilities"]["streaming"]);

        $sendResponse = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:send",
                Json::encode([
                    "message" => [
                        "messageId" => "task-1",
                        "contextId" => "ctx-1",
                        "role" => "user",
                        "parts" => [
                            ["kind" => "text", "text" => "plan route"],
                            [
                                "kind" => "data",
                                "data" => ["priority" => "high"],
                            ],
                        ],
                    ],
                ]),
            ),
        );
        $payload = Json::decodeObject($sendResponse->body);

        self::assertSame(200, $sendResponse->statusCode);
        self::assertSame("task-1", $payload["task"]["id"]);
        self::assertSame("ctx-1", $payload["task"]["contextId"]);
        self::assertSame("completed", $payload["task"]["status"]["state"]);
        self::assertSame(
            "route ready",
            $payload["task"]["artifacts"][0]["parts"][0]["text"],
        );
        self::assertIsArray($worker->inputs[0]);
        self::assertInstanceOf(JsonBlock::class, $worker->inputs[0][1]);
        $storedTask = $server->taskStore()->find("task-1");
        self::assertIsArray($storedTask);
        self::assertSame("completed", $storedTask["status"]["state"]);
    }

    public function testStreamEndpointMapsAgentEventsToStatusAndArtifactEvents(): void
    {
        $worker = $this->agent("worker", [
            new ModelMessageStartEvent(Role::Assistant),
            new ModelContentBlockStartEvent(),
            new ModelContentBlockDeltaEvent([
                "type" => "textDelta",
                "text" => "hello ",
            ]),
            new ModelContentBlockDeltaEvent([
                "type" => "textDelta",
                "text" => "world",
            ]),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent(StopReason::EndTurn),
        ]);
        $server = new Server([new AgentExecutor($worker)]);
        $handler = $server->httpHandler($this->agentCard());

        $response = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:stream",
                Json::encode([
                    "message" => [
                        "messageId" => "stream-task",
                        "contextId" => "ctx-stream",
                        "role" => "user",
                        "parts" => [["kind" => "text", "text" => "say hello"]],
                    ],
                ]),
            ),
        );
        $events = $this->ssePayloads($response->body);

        self::assertSame(200, $response->statusCode);
        self::assertSame(
            "text/event-stream",
            $response->headers["Content-Type"],
        );
        self::assertCount(5, $events);
        self::assertSame("working", $events[0]["task"]["status"]["state"]);
        self::assertFalse($events[1]["artifactUpdate"]["append"]);
        self::assertSame(
            "hello ",
            $events[1]["artifactUpdate"]["artifact"]["parts"][0]["text"],
        );
        self::assertTrue($events[2]["artifactUpdate"]["append"]);
        self::assertSame(
            "world",
            $events[2]["artifactUpdate"]["artifact"]["parts"][0]["text"],
        );
        self::assertTrue($events[3]["artifactUpdate"]["lastChunk"]);
        self::assertSame(
            "completed",
            $events[4]["statusUpdate"]["status"]["state"],
        );

        $stored = $server->taskStore()->find("stream-task");
        self::assertIsArray($stored);
        self::assertSame("completed", $stored["status"]["state"]);
        self::assertSame(
            "hello world",
            $stored["artifacts"][0]["parts"][0]["text"] .
                $stored["artifacts"][0]["parts"][1]["text"],
        );
    }

    public function testJsonRpcSendAndTaskLookupUseTaskStore(): void
    {
        $worker = $this->agent("worker", Events::text("rpc complete"));
        $server = new Server([new AgentExecutor($worker)]);
        $handler = $server->httpHandler($this->agentCard());

        $send = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "request-1",
                    "method" => "SendMessage",
                    "params" => [
                        "message" => [
                            "messageId" => "rpc-task",
                            "contextId" => "ctx-rpc",
                            "role" => "user",
                            "parts" => [
                                ["kind" => "text", "text" => "run rpc"],
                            ],
                        ],
                    ],
                ]),
            ),
        );
        $sendPayload = Json::decodeObject($send->body);

        self::assertSame("2.0", $sendPayload["jsonrpc"]);
        self::assertSame("request-1", $sendPayload["id"]);
        self::assertSame(
            "rpc complete",
            $sendPayload["result"]["task"]["artifacts"][0]["parts"][0]["text"],
        );

        $lookup = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "request-2",
                    "method" => "GetTask",
                    "params" => ["id" => "rpc-task"],
                ]),
            ),
        );
        $lookupPayload = Json::decodeObject($lookup->body);

        self::assertSame("request-2", $lookupPayload["id"]);
        self::assertSame("rpc-task", $lookupPayload["result"]["task"]["id"]);
        self::assertSame(
            "completed",
            $lookupPayload["result"]["task"]["status"]["state"],
        );
    }

    /** @param list<ModelStreamEvent> $events */
    private function agent(string $id, array $events): A2AProtocolFakeAgent
    {
        return new A2AProtocolFakeAgent($id, $events);
    }

    private function agentCard(): A2AAgentCard
    {
        return new A2AAgentCard(
            name: "Route Planner",
            description: "Plans routes.",
            version: "1.0.0",
            url: "https://example.test/a2a",
            capabilities: ["streaming" => true],
            defaultInputModes: ["text/plain"],
            defaultOutputModes: ["text/plain"],
            supportedInterfaces: [
                [
                    "url" => "https://example.test/a2a",
                    "protocolBinding" => "HTTP+JSON",
                    "protocolVersion" => "1.0",
                ],
                [
                    "url" => "https://example.test/a2a",
                    "protocolBinding" => "JSONRPC",
                    "protocolVersion" => "1.0",
                ],
            ],
        );
    }

    /** @return list<array<string, mixed>> */
    private function ssePayloads(string $body): array
    {
        $payloads = [];
        foreach (explode("\n\n", trim($body)) as $chunk) {
            if ($chunk === "") {
                continue;
            }

            self::assertStringStartsWith("data: ", $chunk);
            $payloads[] = Json::decodeObject(substr($chunk, 6));
        }

        return $payloads;
    }
}
