<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Experimental\Bidi\Models\FakeBidiTransport;
use Strands\Experimental\Bidi\Models\GeminiLiveBidiModel;
use Strands\Experimental\Bidi\Models\GeminiLiveBidiTransport;
use Strands\Experimental\Bidi\Models\NovaSonicBidiModel;
use Strands\Experimental\Bidi\Models\NovaSonicBidiTransport;
use Strands\Experimental\Bidi\Models\OpenAIRealtimeBidiModel;
use Strands\Experimental\Bidi\Models\OpenAIRealtimeBidiTransport;
use Strands\Experimental\Bidi\Models\ReplayBidiModel;
use Strands\Experimental\Bidi\Types\BidiConnectionCloseEvent;
use Strands\Experimental\Bidi\Types\BidiEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiToolResultEvent;
use Strands\Experimental\Bidi\Types\BidiToolResultMessageEvent;
use Strands\Experimental\Bidi\Types\BidiToolUseStreamEvent;
use Strands\Experimental\Hooks\BidiAfterToolCallEvent;
use Strands\Experimental\Hooks\BidiBeforeToolCallEvent;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class BidiToolExecutionParityTest extends TestCase
{
    public function testBidiAgentLoopExecutesModelRequestedToolAndSendsResult(): void
    {
        $model = new ReplayBidiModel([
            new BidiToolUseStreamEvent(
                new ToolUseBlock("lookup", "tool-1", ["query" => "php"]),
            ),
            new BidiConnectionCloseEvent("connection-1", "user_request"),
        ]);
        $agent = new BidiAgent(model: $model, tools: [$this->lookupTool()]);
        $beforeHookSawTool = false;
        $afterHookStatus = null;
        $agent->addHook(BidiBeforeToolCallEvent::class, static function (
            BidiBeforeToolCallEvent $event,
        ) use (&$beforeHookSawTool): void {
            $beforeHookSawTool = $event->toolUse->name === "lookup";
            $event->invocationState["tenant"] = "hooked";
        });
        $agent->addHook(BidiAfterToolCallEvent::class, static function (
            BidiAfterToolCallEvent $event,
        ) use (&$afterHookStatus): void {
            $afterHookStatus = $event->result->status;
        });

        $agent->start(["tenant" => "original"]);
        $events = iterator_to_array($agent->receive(), false);
        $agent->stop();

        self::assertTrue($beforeHookSawTool);
        self::assertSame("success", $afterHookStatus);
        self::assertInstanceOf(ToolResultBlock::class, $model->sent[0]);
        self::assertSame("tool-1", $model->sent[0]->toolUseId);
        self::assertSame("success", $model->sent[0]->status);
        self::assertInstanceOf(TextBlock::class, $model->sent[0]->content[0]);
        self::assertSame(
            "lookup php for hooked",
            $model->sent[0]->content[0]->text,
        );

        self::assertContains(
            BidiToolUseStreamEvent::TYPE,
            $this->eventTypes($events),
        );
        self::assertContains(
            BidiToolResultEvent::TYPE,
            $this->eventTypes($events),
        );
        self::assertContains(
            BidiToolResultMessageEvent::TYPE,
            $this->eventTypes($events),
        );

        self::assertCount(2, $agent->messages());
        self::assertInstanceOf(
            ToolUseBlock::class,
            $agent->messages()[0]->content[0],
        );
        self::assertInstanceOf(
            ToolResultBlock::class,
            $agent->messages()[1]->content[0],
        );
    }

    public function testBidiEventFactoryHydratesToolUseStreamEvents(): void
    {
        $event = BidiEvent::fromArray([
            "type" => "tool_use_stream",
            "current_tool_use" => [
                "name" => "lookup",
                "toolUseId" => "tool-2",
                "input" => ["query" => "factory"],
            ],
        ]);

        self::assertInstanceOf(BidiToolUseStreamEvent::class, $event);
        self::assertSame("lookup", $event->currentToolUse->name);
        self::assertSame("tool-2", $event->currentToolUse->toolUseId);
        self::assertSame(["query" => "factory"], $event->currentToolUse->input);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testProviderFakeTransportsTriggerToolExecutionAndReceiveResults(): void
    {
        ini_set("memory_limit", "1024M");

        $cases = [
            [
                new FakeBidiTransport(
                    [
                        [
                            "type" => "response.output_item.added",
                            "item" => [
                                "type" => "function_call",
                                "call_id" => "openai-tool",
                                "name" => "lookup",
                            ],
                        ],
                        [
                            "type" => "response.function_call_arguments.delta",
                            "call_id" => "openai-tool",
                            "delta" => '{"query":"openai"}',
                        ],
                        [
                            "type" => "response.function_call_arguments.done",
                            "call_id" => "openai-tool",
                        ],
                    ],
                    "openai-connection",
                ),
                static fn(
                    FakeBidiTransport $transport,
                ): OpenAIRealtimeBidiModel => new OpenAIRealtimeBidiModel(
                    clientConfig: ["api_key" => "test-key"],
                    transport: $transport,
                ),
                "openai_realtime",
                "openai-tool",
                "lookup openai for none",
            ],
            [
                new FakeBidiTransport(
                    [
                        [
                            "tool_call" => [
                                "function_calls" => [
                                    [
                                        "id" => "gemini-tool",
                                        "name" => "lookup",
                                        "args" => ["query" => "gemini"],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    "gemini-connection",
                ),
                static fn(
                    FakeBidiTransport $transport,
                ): GeminiLiveBidiModel => new GeminiLiveBidiModel(
                    clientConfig: ["api_key" => "test-key"],
                    transport: $transport,
                ),
                "gemini_live",
                "gemini-tool",
                "lookup gemini for none",
            ],
            [
                new FakeBidiTransport(
                    [
                        [
                            "toolUse" => [
                                "toolUseId" => "nova-tool",
                                "toolName" => "lookup",
                                "content" => '{"query":"nova"}',
                            ],
                        ],
                    ],
                    "nova-connection",
                ),
                static fn(
                    FakeBidiTransport $transport,
                ): NovaSonicBidiModel => new NovaSonicBidiModel(
                    transport: $transport,
                ),
                "nova_sonic",
                "nova-tool",
                "lookup nova for none",
            ],
        ];

        foreach (
            $cases as [$transport, $factory, $provider, $toolUseId, $text]
        ) {
            self::assertInstanceOf(FakeBidiTransport::class, $transport);
            $model = $factory($transport);
            $agent = new BidiAgent(model: $model, tools: [$this->lookupTool()]);

            $agent->start();
            $events = iterator_to_array($agent->receive(), false);
            $agent->stop();

            self::assertContains(
                BidiToolUseStreamEvent::TYPE,
                $this->eventTypes($events),
            );
            self::assertContains(
                BidiToolResultEvent::TYPE,
                $this->eventTypes($events),
            );
            self::assertSame($provider, $transport->connections[0]["provider"]);
            self::assertSame("tool_result", $transport->sent[0]["type"]);
            self::assertSame($provider, $transport->sent[0]["provider"]);
            self::assertSame(
                $toolUseId,
                $transport->sent[0]["tool_result"]["toolUseId"],
            );
            self::assertSame(
                $text,
                $transport->sent[0]["tool_result"]["content"][0]["text"],
            );
        }
    }

    public function testProviderModelsDefaultToRealInjectableTransports(): void
    {
        self::assertInstanceOf(
            OpenAIRealtimeBidiTransport::class,
            new OpenAIRealtimeBidiModel(
                clientConfig: ["api_key" => "test-key"],
            )->transport(),
        );
        self::assertInstanceOf(
            GeminiLiveBidiTransport::class,
            new GeminiLiveBidiModel(
                clientConfig: ["api_key" => "test-key"],
            )->transport(),
        );
        self::assertInstanceOf(
            NovaSonicBidiTransport::class,
            new NovaSonicBidiModel()->transport(),
        );
    }

    private function lookupTool(): FunctionTool
    {
        return new FunctionTool(
            name: "lookup",
            description: "Look up deterministic test data.",
            inputSchema: [
                "type" => "object",
                "properties" => [
                    "query" => ["type" => "string"],
                ],
                "required" => ["query"],
            ],
            handler: static function (
                array $input,
                ToolContext $context,
            ): string {
                return sprintf(
                    "lookup %s for %s",
                    (string) $input["query"],
                    (string) $context->invocationState->get("tenant", "none"),
                );
            },
        );
    }

    /**
     * @param list<BidiOutputEvent> $events
     * @return list<string>
     */
    private function eventTypes(array $events): array
    {
        return array_map(
            static fn(BidiOutputEvent $event): string => $event->type(),
            $events,
        );
    }
}
