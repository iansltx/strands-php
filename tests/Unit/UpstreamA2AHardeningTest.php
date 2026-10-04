<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\A2A\AgentExecutor;
use Strands\A2A\A2AAgentCard;
use Strands\A2A\A2AInterrupts;
use Strands\A2A\HttpRequest;
use Strands\A2A\InvalidParamsException;
use Strands\A2A\Server;
use Strands\A2A\Task;
use Strands\A2A\TaskResult;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Interrupt\Interrupt;
use Strands\Messages\JsonBlock;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Session\SessionManager;
use Strands\Support\Json;
use Strands\Tests\Fixtures\A2A\A2AEchoAgent;
use Strands\Tests\Fixtures\A2A\A2AInterruptFakeAgent;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\VendedPlugins\HumanInTheLoop;

/**
 * Ports the upstream A2A hardening suite: per-context factory isolation (398343fa), the interrupt
 * round trip over A2A (aae087d6), the agent card URL override (5afa2901), and converter semantics
 * (7f2b0c5e). Everything runs locally or against scripted fakes; nothing touches the network.
 */
final class UpstreamA2AHardeningTest extends TestCase
{
    // ── Agent factory isolation (398343fa) ─────────────────────────────────

    public function testPerContextBuildsOneAgentPerContextAndReusesIt(): void
    {
        $built = [];
        $agents = [];
        $executor = AgentExecutor::perContext(
            function (string $contextId) use (&$built, &$agents): A2AEchoAgent {
                $built[] = $contextId;
                $agent = new A2AEchoAgent($contextId);
                $agents[] = $agent;

                return $agent;
            },
        );

        self::assertSame(AgentExecutor::FACTORY_ID, $executor->id());

        $this->runTask($executor, "ctx-A", "task-a-1", "first");
        $this->runTask($executor, "ctx-A", "task-a-2", "second");
        $this->runTask($executor, "ctx-B", "task-b-1", "first");

        // Factory invoked once per distinct context, not per request.
        self::assertSame(["ctx-A", "ctx-B"], $built);
        self::assertCount(2, $agents);
        self::assertNotSame($agents[0], $agents[1]);
        self::assertSame(
            ["ECHO[1]: first", "ECHO[3]: second"],
            $agents[0]->responses,
        );
        self::assertSame(["ECHO[1]: first"], $agents[1]->responses);
    }

    public function testPerContextIsolatesHistoryAcrossContexts(): void
    {
        $executor = AgentExecutor::perContext(
            fn (string $contextId): A2AEchoAgent => new A2AEchoAgent($contextId),
        );

        $resultA1 = $this->runTask($executor, "ctx-A", "task-a-1", "SECRET-AAAA");
        self::assertStringStartsWith("ECHO[1]:", $resultA1->text);
        self::assertStringContainsString("SECRET-AAAA", $resultA1->text);

        // ctx-A turn 2 continues its own history (user + assistant + new user).
        $resultA2 = $this->runTask($executor, "ctx-A", "task-a-2", "again");
        self::assertStringStartsWith("ECHO[3]:", $resultA2->text);

        // ctx-B starts fresh; nothing from ctx-A's conversation leaks in.
        $resultB1 = $this->runTask($executor, "ctx-B", "task-b-1", "what did prev say");
        self::assertStringStartsWith("ECHO[1]:", $resultB1->text);
        self::assertStringNotContainsString("SECRET-AAAA", $resultB1->text);
    }

    public function testPerContextEvictsLeastRecentlyUsedContext(): void
    {
        $executor = AgentExecutor::perContext(
            fn (): A2AEchoAgent => new A2AEchoAgent("echo"),
            2,
        );

        $this->runTask($executor, "ctx-A", "task-a-1", "hi");
        $this->runTask($executor, "ctx-B", "task-b-1", "hi");
        $this->runTask($executor, "ctx-A", "task-a-2", "again"); // touch A
        $this->runTask($executor, "ctx-C", "task-c-1", "hi"); // evicts B

        self::assertSame(["ctx-A", "ctx-C"], $executor->contextIds());
    }

    public function testMaxContextsMustBePositive(): void
    {
        $this->expectInvalidArgument("max_contexts must be >= 1, got 0");

        AgentExecutor::perContext(fn (): A2AEchoAgent => new A2AEchoAgent("echo"), 0);
    }

    public function testConstructorRequiresExactlyOneOfAgentOrFactory(): void
    {
        $this->expectInvalidArgument("Provide exactly one of 'agent' or 'agent_factory'.");

        new AgentExecutor();
    }

    public function testConstructorRejectsAgentCombinedWithFactory(): void
    {
        $this->expectInvalidArgument("Provide exactly one of 'agent' or 'agent_factory'.");

        new AgentExecutor(
            agent: new A2AEchoAgent("echo"),
            agentFactory: fn (string $contextId): A2AEchoAgent => new A2AEchoAgent($contextId),
        );
    }

    public function testSingleAgentWithSessionManagerIsRejected(): void
    {
        $agent = new Agent(
            new AgentConfig(
                model: new ScriptedModel([Events::text("done")]),
                sessionManager: $this->sessionManagerStub(),
            ),
        );

        $this->expectInvalidArgument(
            "A single 'agent' with a session_manager is not supported: the session manager "
            . "persists every context's messages into one interleaved session. Use "
            . "'agent_factory' to build a per-context agent with its own session_manager.",
        );

        new AgentExecutor($agent);
    }

    public function testPerContextFactoryRequiresTaskContextId(): void
    {
        $executor = AgentExecutor::perContext(
            fn (): A2AEchoAgent => new A2AEchoAgent("echo"),
        );

        $this->expectInvalidArgument("Request is missing a context_id");

        $executor->execute(Task::create("hello", "task-no-context"));
    }

    public function testSingleAgentModePreservesSeededHistory(): void
    {
        $shared = new A2AEchoAgent("shared", seededMessages: 1);
        $executor = new AgentExecutor($shared);

        $result = $this->runTask($executor, null, "task-seeded", "hello");

        self::assertSame("ECHO[2]: hello", $result->text);
    }

    // ── Interrupt round trip (aae087d6): inbound validation and resume ────

    public function testInterruptResponseReachesAgentAsResumePayloadNotText(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        $result = $executor->execute($this->resumeTask("task-resume", [
            ["interruptId" => "int-1", "response" => ["approved" => true]],
        ]));

        self::assertSame(A2AInterruptFakeAgent::RESUMED_TEXT, $result->text);
        self::assertSame(
            [[["interruptId" => "int-1", "response" => ["approved" => true]]]],
            $fake->resumes,
        );
        self::assertSame([], $fake->invocations, "conversational invoke must not run");
    }

    public function testMultipleInterruptResponsesAreAllDelivered(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1", "int-2"));
        $executor = new AgentExecutor($fake);

        $executor->execute($this->resumeTask("task-resume", [
            ["interruptId" => "int-1", "response" => "yes"],
            ["interruptId" => "int-2", "response" => "no"],
        ]));

        self::assertCount(1, $fake->resumes);
        self::assertSame(
            [
                ["interruptId" => "int-1", "response" => "yes"],
                ["interruptId" => "int-2", "response" => "no"],
            ],
            $fake->resumes[0],
        );
    }

    public function testNullInterruptResponseIsRejected(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        $this->expectResumeError(
            "Interrupt response for 'int-1' must provide a non-null 'response'",
        );
        $executor->execute($this->resumeTask("task-resume", [
            ["interruptId" => "int-1", "response" => null],
        ]));
    }

    public function testFalsyInterruptResponseIsValid(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        $result = $executor->execute($this->resumeTask("task-resume", [
            ["interruptId" => "int-1", "response" => false],
        ]));

        self::assertSame(
            [[["interruptId" => "int-1", "response" => false]]],
            $fake->resumes,
        );
        self::assertSame(A2AInterruptFakeAgent::RESUMED_TEXT, $result->text);
    }

    public function testInterruptResponseForUnknownIdFailsClosed(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        $this->expectResumeError("No pending interrupt matches id(s): int-other");
        $executor->execute($this->resumeTask("task-resume", [
            ["interruptId" => "int-other", "response" => ["approved" => true]],
        ]));
    }

    public function testInterruptResponseWhenNotParkedFailsClosed(): void
    {
        $fake = new A2AInterruptFakeAgent();
        $executor = new AgentExecutor($fake);

        $this->expectResumeError("Received interrupt responses but no interrupt is pending");
        $executor->execute($this->resumeTask("task-resume", [
            ["interruptId" => "int-1", "response" => ["approved" => true]],
        ]));
    }

    public function testInterruptResponseForNonInterruptCapableAgentFailsClosed(): void
    {
        $worker = new A2AEchoAgent("worker");
        $executor = new AgentExecutor($worker);

        $this->expectResumeError("Received interrupt responses but no interrupt is pending");
        $executor->execute($this->resumeTask("task-resume", [
            ["interruptId" => "int-1", "response" => ["approved" => true]],
        ]));
        self::assertSame([], $worker->responses);
    }

    public function testRejectedResumeLeavesInterruptParked(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        try {
            $executor->execute($this->resumeTask("task-resume", [
                ["interruptId" => "int-other", "response" => "yes"],
            ]));
            self::fail("Expected the rejected resume to raise.");
        } catch (InvalidParamsException $exception) {
            self::assertSame("No pending interrupt matches id(s): int-other", $exception->getMessage());
        }

        self::assertTrue($fake->isInterrupted());
        self::assertSame("int-1", $fake->interrupts()[0]->id ?? null);
        self::assertSame([], $fake->resumes);
    }

    public function testDuplicateInterruptResponsesAreRejected(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        $this->expectResumeError("Duplicate interrupt response for 'int-1'");
        $executor->execute($this->resumeTask("task-resume", [
            ["interruptId" => "int-1", "response" => ["approved" => true]],
            ["interruptId" => "int-1", "response" => ["approved" => false]],
        ]));
    }

    public function testUnknownInterruptIdsAreListedSorted(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        $this->expectResumeError("No pending interrupt matches id(s): int-b, int-c");
        $executor->execute($this->resumeTask("task-resume", [
            ["interruptId" => "int-c", "response" => 1],
            ["interruptId" => "int-b", "response" => 2],
        ]));
    }

    /** @param list<array<string, mixed>> $payloads */
    #[DataProvider("malformedInterruptResponseProvider")]
    public function testMalformedInterruptResponseIsRejected(
        array $payloads,
        string $message,
    ): void {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        $this->expectResumeError($message);
        $blocks = [];
        foreach ($payloads as $payload) {
            $blocks[] = new JsonBlock($payload);
        }
        $executor->execute(
            Task::create(
                input: "ignored",
                id: "task-malformed",
                metadata: ["a2aContextId" => "ctx-malformed"],
                content: $blocks,
            ),
        );
    }

    /** @return array<string, list{list<array<string, mixed>>, string}> */
    public static function malformedInterruptResponseProvider(): array
    {
        $errorShape = "'interruptResponse' must be an object with 'interruptId' and 'response'";

        return [
            "scalar-interrupt-response" => [
                [["interruptResponse" => "not-an-object"]],
                $errorShape,
            ],
            "missing-interrupt-id" => [
                [["interruptResponse" => ["response" => "yes"]]],
                "Interrupt response is missing a non-empty 'interruptId'",
            ],
            "blank-interrupt-id" => [
                [["interruptResponse" => ["interruptId" => "", "response" => "yes"]]],
                "Interrupt response is missing a non-empty 'interruptId'",
            ],
            "numeric-interrupt-id" => [
                [["interruptResponse" => ["interruptId" => 42, "response" => "yes"]]],
                "Interrupt response is missing a non-empty 'interruptId'",
            ],
            "missing-response" => [
                [["interruptResponse" => ["interruptId" => "int-1"]]],
                "Interrupt response for 'int-1' must provide a non-null 'response'",
            ],
        ];
    }

    public function testInterruptResponseMixedWithOtherPartsIsRejected(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        $this->expectResumeError(
            "A message carrying interrupt responses must not contain other content parts",
        );
        $executor->execute(
            Task::create(
                input: "ignored",
                id: "task-mixed",
                metadata: ["a2aContextId" => "ctx-mixed"],
                content: [
                    new JsonBlock([
                        A2AInterrupts::RESPONSE_KEY => [
                            "interruptId" => "int-1",
                            "response" => ["approved" => true],
                        ],
                    ]),
                    new TextBlock("and also do something else"),
                ],
            ),
        );
    }

    public function testNewMessageWhileParkedFailsClosed(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        $this->expectResumeError(
            "Task is awaiting an interrupt response and cannot accept a new message",
        );
        $executor->execute(Task::create("never mind, do something else", "task-fresh"));
        self::assertSame([], $fake->resumes);
    }

    public function testOrdinaryDataPartStillReachesGenericContentPath(): void
    {
        $fake = new A2AInterruptFakeAgent();
        $executor = new AgentExecutor($fake);

        $executor->execute(
            Task::create(
                input: "ignored",
                id: "task-data",
                metadata: ["a2aContextId" => "ctx-data"],
                content: [new JsonBlock(["campaign" => "spring", "budget" => 100])],
            ),
        );

        self::assertSame([], $fake->resumes);
        $input = $fake->invocations[0] ?? null;
        self::assertIsArray($input);
        $block = $input[0] ?? null;
        self::assertInstanceOf(JsonBlock::class, $block);
        self::assertSame(["campaign" => "spring", "budget" => 100], $block->json);
    }

    // ── Interrupt round trip (aae087d6): streaming resume ─────────────────

    public function testStreamingResumeRoutesThroughStreamResume(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        $stream = $executor->stream($this->resumeTask("task-stream-resume", [
            ["interruptId" => "int-1", "response" => ["approved" => true]],
        ]));
        $events = iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertSame(
            [[["interruptId" => "int-1", "response" => ["approved" => true]]]],
            $fake->resumes,
        );
        self::assertSame(A2AInterruptFakeAgent::RESUMED_TEXT, (string) $result->text);

        $types = [];
        foreach ($events as $event) {
            $types[] = $event->type;
        }
        self::assertSame(["task", "artifactUpdate", "artifactUpdate", "statusUpdate"], $types);
        self::assertSame(
            "resumed-ok",
            $events[1]->data["artifact"]["parts"][0]["text"] ?? null,
        );
        self::assertSame(
            "completed",
            $events[3]->data["status"]["state"] ?? null,
        );
    }

    public function testStreamingNewMessageWhileParkedFailsClosed(): void
    {
        $fake = new A2AInterruptFakeAgent($this->interrupts("int-1"));
        $executor = new AgentExecutor($fake);

        $stream = $executor->stream(Task::create("fresh turn", "task-parked-stream"));

        $this->expectException(InvalidParamsException::class);
        $this->expectExceptionMessage(
            "Task is awaiting an interrupt response and cannot accept a new message",
        );
        iterator_to_array($stream, false);
    }

    // ── Interrupt round trip (aae087d6): outbound advertisement ───────────

    public function testInterruptAdvertisementCarriesIdsInDataPart(): void
    {
        $fake = new A2AInterruptFakeAgent();
        $fake->advertises([
            new Interrupt(
                id: "v1:tool_call:tu-1:abc",
                name: "approve_campaign",
                reason: ["name" => "spring"],
            ),
        ])->interruptOnConversational();
        $executor = new AgentExecutor($fake);

        $message = $this->streamStatusMessage($executor, "task-out", "ctx-out");
        $parts = $this->partsOf($message);

        self::assertCount(2, $parts);
        self::assertSame(
            "Agent requires input:\n- approve_campaign: {\"name\":\"spring\"}",
            $parts[0]["text"] ?? null,
        );
        self::assertSame(
            [
                "kind" => "data",
                "data" => [
                    A2AInterrupts::ADVERTISEMENT_KEY => [
                        [
                            "interruptId" => "v1:tool_call:tu-1:abc",
                            "name" => "approve_campaign",
                            "reason" => ["name" => "spring"],
                        ],
                    ],
                ],
            ],
            $parts[1],
        );
    }

    public function testInterruptAdvertisementKeepsHumanReadableTextPartFirst(): void
    {
        $fake = new A2AInterruptFakeAgent();
        $fake->advertises([
            new Interrupt(id: "int-1", name: "approval", reason: "Need user approval"),
        ])->interruptOnConversational();
        $executor = new AgentExecutor($fake);

        $parts = $this->partsOf($this->streamStatusMessage($executor, "task-out", "ctx-out"));

        $first = $parts[0] ?? [];
        self::assertSame("text", $first["kind"] ?? null);
        self::assertStringContainsString("approval", (string) ($first["text"] ?? ""));
        self::assertStringContainsString("Need user approval", (string) ($first["text"] ?? ""));
    }

    public function testInterruptAdvertisementCoversEveryPendingId(): void
    {
        $fake = new A2AInterruptFakeAgent();
        $fake->advertises($this->interrupts("int-1", "int-2"))->interruptOnConversational();
        $executor = new AgentExecutor($fake);

        $parts = $this->partsOf($this->streamStatusMessage($executor, "task-out", "ctx-out"));

        $ids = [];
        $data = $parts[1]["data"][A2AInterrupts::ADVERTISEMENT_KEY] ?? null;
        if (is_array($data)) {
            foreach ($data as $entry) {
                if (is_array($entry) && is_string($entry["interruptId"] ?? null)) {
                    $ids[] = $entry["interruptId"];
                }
            }
        }

        self::assertSame(["int-1", "int-2"], $ids);
    }

    public function testInterruptReasonThatCantBeEncodedFallsBackToText(): void
    {
        $fake = new A2AInterruptFakeAgent();
        $fake->advertises([
            new Interrupt(id: "int-1", name: "approval", reason: INF),
        ])->interruptOnConversational();
        $executor = new AgentExecutor($fake);

        $parts = $this->partsOf($this->streamStatusMessage($executor, "task-out", "ctx-out"));
        $reason = $parts[1]["data"]["interrupts"][0]["reason"] ?? null;

        self::assertSame("INF", $reason);
    }

    public function testInterruptWithoutDetailsSendsNoDataPart(): void
    {
        $fake = new A2AInterruptFakeAgent();
        $fake->interruptOnConversational();
        $executor = new AgentExecutor($fake);

        $parts = $this->partsOf($this->streamStatusMessage($executor, "task-out", "ctx-out"));

        self::assertCount(1, $parts);
        self::assertSame(
            "Agent requires additional input to continue",
            $parts[0]["text"] ?? null,
        );
    }

    public function testSyncSendAdvertisementUsesTheSameWireShape(): void
    {
        $fake = new A2AInterruptFakeAgent();
        $fake->advertises([
            new Interrupt(id: "int-1", name: "approval", reason: "Need user approval"),
        ])->interruptOnConversational();
        $handler = (new Server([new AgentExecutor($fake)]))->httpHandler($this->agentCard());

        $response = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:send",
                Json::encode($this->sendMessage(["kind" => "text"], "task-sync")),
            ),
        );
        $payload = Json::decodeObject($response->body);
        $message = $payload["task"]["status"]["message"] ?? [];

        self::assertSame(
            [
                "kind" => "text",
                "text" => "Agent requires input:\n- approval: Need user approval",
            ],
            $message["parts"][0] ?? null,
        );
        self::assertSame(
            [
                "kind" => "data",
                "data" => [
                    "interrupts" => [
                        [
                            "interruptId" => "int-1",
                            "name" => "approval",
                            "reason" => "Need user approval",
                        ],
                    ],
                ],
            ],
            $message["parts"][1] ?? null,
        );
    }

    // ── Interrupt round trip (aae087d6): protocol codes on the boundary ───

    public function testJsonRpcReportsInvalidParamsWithCode32602(): void
    {
        $fake = new A2AInterruptFakeAgent();
        $handler = (new Server([new AgentExecutor($fake)]))->httpHandler($this->agentCard());

        $response = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-resume",
                    "method" => "SendMessage",
                    "params" => [
                        "message" => [
                            "messageId" => "task-rpc-resume",
                            "contextId" => "ctx-rpc",
                            "parts" => [
                                [
                                    "kind" => "data",
                                    "data" => [
                                        A2AInterrupts::RESPONSE_KEY => [
                                            "interruptId" => "int-1",
                                            "response" => ["approved" => true],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]),
            ),
        );
        $payload = Json::decodeObject($response->body);

        self::assertSame(-32602, $payload["error"]["code"] ?? null);
        self::assertSame(
            "Received interrupt responses but no interrupt is pending",
            $payload["error"]["message"] ?? null,
        );
        self::assertSame([], $fake->resumes);
    }

    /**
     * Full round trip against a real Agent: a tool call parks an interrupt over A2A, the client
     * answers with an interrupt-response DataPart, and the same agent resumes to completion.
     */
    public function testJsonRpcInterruptRoundTripWithRealAgent(): void
    {
        $calls = 0;
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::toolUse("publish", "tool-1", '{"campaign":"spring"}'),
                Events::text("done"),
            ]),
            tools: [$this->countingTool("publish", $calls)],
            plugins: [new HumanInTheLoop()],
        ));
        $handler = (new Server([new AgentExecutor($agent)]))->httpHandler($this->agentCard());

        $parked = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:send",
                Json::encode($this->sendMessage(
                    ["kind" => "text", "text" => "publish the campaign"],
                    "task-round-1",
                    "ctx-live",
                )),
            ),
        );
        $parkedPayload = Json::decodeObject($parked->body);
        $parts = $parkedPayload["task"]["status"]["message"]["parts"] ?? null;

        self::assertSame(200, $parked->statusCode);
        self::assertSame(
            "input-required",
            $parkedPayload["task"]["status"]["state"] ?? null,
        );
        self::assertIsArray($parts);
        self::assertSame("hitl-tool-1", $parts[1]["data"]["interrupts"][0]["interruptId"] ?? null);

        // GetTask on the parked task surfaces the same advertisement.
        $lookup = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a",
                Json::encode([
                    "jsonrpc" => "2.0",
                    "id" => "req-lookup",
                    "method" => "GetTask",
                    "params" => ["id" => "task-round-1"],
                ]),
            ),
        );
        $lookupPayload = Json::decodeObject($lookup->body);
        $lookupParts = $lookupPayload["result"]["task"]["status"]["message"]["parts"] ?? null;

        self::assertSame("hitl-tool-1", $lookupParts[1]["data"]["interrupts"][0]["interruptId"] ?? null);

        $resumed = $handler->handle(
            new HttpRequest(
                "POST",
                "/a2a/message:send",
                Json::encode($this->sendMessage([
                    "kind" => "data",
                    "data" => [
                        "interruptResponse" => [
                            "interruptId" => "hitl-tool-1",
                            "response" => "yes",
                        ],
                    ],
                ], "task-round-2", "ctx-live")),
            ),
        );
        $resumedPayload = Json::decodeObject($resumed->body);

        self::assertSame(
            "completed",
            $resumedPayload["task"]["status"]["state"] ?? null,
        );
        self::assertSame(
            "done",
            $resumedPayload["task"]["artifacts"][0]["parts"][0]["text"] ?? null,
        );
        self::assertSame(1, $calls);
        self::assertFalse($agent->isInterrupted());
    }

    // ── Agent card URL override (5afa2901) ────────────────────────────────

    public function testAgentCardUrlDefaultsToPerCallUrl(): void
    {
        $server = new Server();

        self::assertSame("https://my-alb.amazonaws.com/agent1/", $server->agentCardUrl(
            "https://my-alb.amazonaws.com/agent1/",
        ));
        $card = $server->agentCard("https://my-alb.amazonaws.com/agent1/");

        self::assertSame("https://my-alb.amazonaws.com/agent1/", $card->url);
    }

    public function testAgentCardUrlOverrideChangesAdvertisedCardUrl(): void
    {
        $server = new Server([new AgentExecutor(new A2AEchoAgent("worker"))]);
        $card = $server->agentCard("https://my-alb.amazonaws.com/agent1");
        self::assertSame("https://my-alb.amazonaws.com/agent1", $card->url);

        $server->setAgentCardUrl("https://advertised.test/worker");
        self::assertSame("https://advertised.test/worker", $server->agentCardUrl());

        $overriddenCard = $server->agentCard("https://my-alb.amazonaws.com/agent1");
        self::assertSame("https://advertised.test/worker", $overriddenCard->url);

        $overriddenCard = $server->agentCard("anything");
        self::assertSame("https://advertised.test/worker", $overriddenCard->url);
    }

    public function testSettingNullAgentCardUrlRestoresPerCallUrl(): void
    {
        $server = new Server();
        $server->setAgentCardUrl("https://advertised.test/worker");
        $server->setAgentCardUrl(null);

        self::assertSame("https://default.test", $server->agentCardUrl("https://default.test"));
    }

    // ── Converter semantics (7f2b0c5e, wire shapes) ───────────────────────

    public function testInterruptResponseDataPartRoundTripsThroughContentAdapter(): void
    {
        $response = ["interruptId" => "int-1", "response" => ["approved" => true]];
        $parts = \Strands\A2A\A2AContentPartAdapter::contentBlocksToParts([
            new JsonBlock([A2AInterrupts::RESPONSE_KEY => $response]),
        ]);

        self::assertSame(
            [["kind" => "data", "data" => ["interruptResponse" => $response]]],
            $parts,
        );

        $blocks = \Strands\A2A\A2AContentPartAdapter::partsToContentBlocks($parts);

        self::assertCount(1, $blocks);
        self::assertInstanceOf(JsonBlock::class, $blocks[0]);
        self::assertSame(["interruptResponse" => $response], $blocks[0]->json);
    }

    public function testTaskStatusMessageFallbackWhenArtifactsAbsent(): void
    {
        // Upstream 7f2b0c5e: the client converter reads task.status.message when the task carries
        // no artifacts. The transport already does this (A2ARemoteTransport::textFromTaskPayload);
        // re-assert the fallback contract through a mocked HTTP response.
        $client = new \GuzzleHttp\Client([
            "handler" => \GuzzleHttp\HandlerStack::create(
                new \GuzzleHttp\Handler\MockHandler([
                    new \GuzzleHttp\Psr7\Response(200, [], Json::encode($this->remoteCard())),
                    new \GuzzleHttp\Psr7\Response(
                        200,
                        [],
                        Json::encode([
                            "task" => [
                                "id" => "remote-task",
                                "contextId" => "ctx-fallback",
                                "status" => [
                                    "state" => "TASK_STATE_COMPLETED",
                                    "message" => [
                                        "messageId" => "status-1",
                                        "role" => "ROLE_AGENT",
                                        "parts" => [["text" => "the answer"]],
                                    ],
                                ],
                            ],
                        ]),
                    ),
                ]),
            ),
        ]);
        $transport = new \Strands\A2A\A2ARemoteTransport(
            new \Strands\A2A\A2ARemoteConfig(endpoint: "https://remote.test", client: $client),
        );

        $result = $transport->dispatch(
            "remote-worker",
            Task::create("ignored", "task-fallback", ["a2aContextId" => "ctx-fallback"]),
        );

        self::assertSame("the answer", $result->text);
        self::assertSame(StopReason::EndTurn, $result->stopReason);
    }

    /** @return array<string, mixed> */
    private function remoteCard(): array
    {
        return [
            "name" => "Remote Worker",
            "description" => "Remote worker agent.",
            "version" => "1.0.0",
            "url" => "https://remote.test/a2a/message:send",
            "capabilities" => ["streaming" => true],
            "supportedInterfaces" => [
                [
                    "url" => "https://remote.test/a2a/message:send",
                    "protocolBinding" => "HTTP+JSON",
                ],
            ],
        ];
    }

    // ── helpers ───────────────────────────────────────────────────────────

    private static function interrupt(string $id, string $name = "approval"): Interrupt
    {
        return new Interrupt(id: $id, name: $name, reason: "Need user approval");
    }

    /** @return list<Interrupt> */
    private function interrupts(string ...$ids): array
    {
        $interrupts = [];
        foreach ($ids as $id) {
            $interrupts[] = self::interrupt($id);
        }

        return $interrupts;
    }

    private function runTask(
        AgentExecutor $executor,
        ?string $contextId,
        string $taskId,
        string $text,
    ): TaskResult {
        $metadata = [];
        if ($contextId !== null) {
            $metadata["a2aContextId"] = $contextId;
        }

        return $executor->execute(Task::create($text, $taskId, $metadata));
    }

    /**
     * @param list<array{interruptId: string, response: mixed}> $responses
     */
    private function resumeTask(string $taskId, array $responses): Task
    {
        $blocks = [];
        foreach ($responses as $response) {
            $blocks[] = new JsonBlock([A2AInterrupts::RESPONSE_KEY => $response]);
        }

        return Task::create(
            input: "ignored",
            id: $taskId,
            metadata: ["a2aContextId" => "ctx-1"],
            content: $blocks,
        );
    }

    /**
     * @param array{kind: string}|array{kind: string, text: string} $part
     * @return array<string, mixed>
     */
    private function sendMessage(array $part, string $taskId, string $contextId = "ctx-1"): array
    {
        return [
            "message" => [
                "messageId" => $taskId,
                "contextId" => $contextId,
                "role" => "user",
                "parts" => [$part],
            ],
        ];
    }

    /**
     * Stream one task and return the final status message payload.
     *
     * @return array<string, mixed>
     */
    private function streamStatusMessage(
        AgentExecutor $executor,
        string $taskId,
        string $contextId,
    ): array {
        $stream = $executor->stream(
            Task::create("do the thing", $taskId, ["a2aContextId" => $contextId]),
        );
        foreach ($stream as $event) {
            if ($event->type === "statusUpdate") {
                $message = $event->data["status"]["message"] ?? null;
                if (is_array($message)) {
                    return $message;
                }
            }
        }

        self::fail("Expected a final status update carrying a message.");
    }

    /**
     * @param array<string, mixed> $message
     * @return list<array<string, mixed>>
     */
    private function partsOf(array $message): array
    {
        $parts = $message["parts"] ?? null;
        if (!is_array($parts)) {
            self::fail("Expected status message parts.");
        }

        $normalized = [];
        foreach ($parts as $part) {
            if (is_array($part)) {
                $normalized[] = $part;
            }
        }

        return $normalized;
    }

    private function expectInvalidArgument(string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
    }

    private function expectResumeError(string $message): void
    {
        $this->expectException(InvalidParamsException::class);
        $this->expectExceptionMessage($message);
    }

    private function sessionManagerStub(): SessionManager
    {
        return new class () implements SessionManager {
            public function save(
                string $sessionId,
                \Strands\Agent\Snapshot $snapshot,
                ?string $snapshotId = null,
            ): string {
                return "stub-snapshot";
            }

            public function load(string $sessionId, string $snapshotId): \Strands\Agent\Snapshot
            {
                throw new \RuntimeException("Session manager stub does not load snapshots.");
            }

            public function loadLatest(string $sessionId): ?\Strands\Agent\Snapshot
            {
                return null;
            }

            /** @return list<string> */
            public function list(string $sessionId): array
            {
                return [];
            }

            public function delete(string $sessionId): void
            {
            }
        };
    }

    private function countingTool(string $name, int &$calls): FunctionTool
    {
        return new FunctionTool(
            $name,
            sprintf("Count calls to %s.", $name),
            ["type" => "object"],
            static function (
                array $_input,
                ToolContext $_context,
            ) use (
                &$calls,
            ): string {
                $calls++;

                return "ok";
            },
        );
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
        );
    }
}
