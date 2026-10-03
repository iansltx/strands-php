<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Exceptions\ModelException;
use Strands\Messages\CachePointBlock;
use Strands\Messages\GuardContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Models\Model;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\Routing\ClassifierStrategy;
use Strands\Models\Routing\FallbackStrategy;
use Strands\Models\Routing\ModelRouter;
use Strands\Models\Routing\RoutingAttempt;
use Strands\Models\Routing\RoutingCandidate;
use Strands\Models\Routing\RoutingContext;
use Strands\Models\Routing\RoutingStrategy;
use Strands\Models\StreamOptions;
use Strands\Plugins\ModelDecorator;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;

final class UpstreamModelRouterTest extends TestCase
{
    public function testFallbackPrefersHealthierCandidatesAndRearmsAfterSuccess(): void
    {
        $primary = $this->namedModel("primary");
        $backup = $this->namedModel("backup");
        $primaryCandidate = new RoutingCandidate($primary, "primary");
        $backupCandidate = new RoutingCandidate($backup, "backup");
        $strategy = new FallbackStrategy();
        $context = new RoutingContext(
            messages: [],
            systemPrompt: null,
            toolSpecs: [],
            candidates: [$backupCandidate, $primaryCandidate],
            attempts: [
                new RoutingAttempt($backupCandidate, new \RuntimeException("down")),
                new RoutingAttempt($primaryCandidate),
                new RoutingAttempt($backupCandidate, new \RuntimeException("down again")),
            ],
        );

        self::assertSame(
            $primaryCandidate,
            $strategy->select($context),
        );
    }

    public function testRouterFailsOverAndKeepsAlreadyYieldedEvents(): void
    {
        $primary = new class extends Model {
            public int $calls = 0;

            public function __construct()
            {
                parent::__construct(["modelId" => "primary"]);
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                $this->calls++;
                yield new ModelContentBlockDeltaEvent([
                    "type" => "textDelta",
                    "text" => "partial",
                ]);
                throw new ModelException("primary failed");
            }
        };
        $backup = new class extends Model {
            public int $calls = 0;

            public function __construct()
            {
                parent::__construct(["modelId" => "backup"]);
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                $this->calls++;
                yield from Events::text("backup");
            }
        };
        $options = new StreamOptions(invocationId: "turn-1");
        $router = new ModelRouter([$primary, $backup]);
        $events = [];
        foreach ($router->stream([Message::user("hi")], $options) as $event) {
            $events[] = $event;
        }

        self::assertInstanceOf(ModelContentBlockDeltaEvent::class, $events[0]);
        self::assertSame("partial", $events[0]->delta["text"]);
        self::assertSame("backup", $router->modelId());
        $result = $router->streamAggregated([Message::user("again")], $options);
        iterator_to_array($result, false);
        self::assertSame("backup", $result->getReturn()->message->text());
        self::assertSame(1, $primary->calls);
        self::assertSame(2, $backup->calls);
    }

    public function testImmediateFailureDoesNotEmitTheFailedCandidate(): void
    {
        $primary = new class extends Model {
            public int $calls = 0;

            public function __construct()
            {
                parent::__construct(["modelId" => "primary"]);
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                $this->calls++;
                throw new ModelException("down");
            }
        };
        $backup = new ScriptedModel([Events::text("ok")]);
        $router = new ModelRouter([$primary, $backup]);
        $result = $router->streamAggregated([Message::user("hi")]);
        iterator_to_array($result, false);

        self::assertSame("ok", $result->getReturn()->message->text());
        self::assertSame(1, $primary->calls);
        self::assertSame(1, $backup->calls);
    }

    public function testSwitchCapAndDeclineLeaveTheOriginalError(): void
    {
        $primary = new class extends Model {
            public function __construct()
            {
                parent::__construct(["modelId" => "primary"]);
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                throw new ModelException("kept");
            }
        };
        $backup = new ScriptedModel([Events::text("unused")]);
        $capped = new ModelRouter([$primary, $backup], maxSwitches: 0);
        try {
            iterator_to_array($capped->stream([Message::user("hi")]), false);
            self::fail("The capped router should have surfaced the original error.");
        } catch (ModelException $exception) {
            self::assertSame("kept", $exception->getMessage());
        }
        self::assertSame(0, $backup->calls);

        $decline = new class implements RoutingStrategy {
            public function select(RoutingContext $context): ?RoutingCandidate
            {
                return $context->attempts === [] ? $context->candidates[0] : null;
            }
        };
        $router = new ModelRouter([$primary, $backup], $decline);
        $this->expectException(ModelException::class);
        iterator_to_array($router->stream([Message::user("hi")]), false);
    }

    public function testInvocationIdKeepsTheSelectionThroughAToolCycle(): void
    {
        $selects = new \stdClass();
        $selects->count = 0;
        $strategy = new class ($selects) implements RoutingStrategy {
            public function __construct(private \stdClass $selects)
            {
            }

            public function select(RoutingContext $context): RoutingCandidate
            {
                $this->selects->count++;

                return $context->candidates[0];
            }
        };
        $model = new ScriptedModel([
            Events::toolUse("echo", "call-1", "{}"),
            Events::text("done"),
            Events::text("next"),
        ]);
        $router = new ModelRouter([$model], $strategy);
        $tool = new FunctionTool(
            "echo",
            "Echo.",
            ["type" => "object"],
            static fn(array $input): string => "ok",
        );
        $agent = new Agent(new AgentConfig($router, tools: [$tool]));

        self::assertSame("done", $agent->invoke("work")->text());
        self::assertSame(1, $selects->count);
        self::assertSame(2, $model->calls);
        self::assertSame("next", $agent->invoke("again")->text());
        self::assertSame(2, $selects->count);
    }

    public function testNestedRouterContributesOneCandidate(): void
    {
        $first = new ScriptedModel([Events::text("first")]);
        $second = new class extends Model {
            public int $calls = 0;

            public function __construct()
            {
                parent::__construct(["modelId" => "second"]);
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                $this->calls++;
                throw new ModelException("second failed");
            }
        };
        $backup = new ScriptedModel([Events::text("backup")]);
        $nestedStrategy = new class implements RoutingStrategy {
            public function select(RoutingContext $context): ?RoutingCandidate
            {
                throw new \RuntimeException("nested unavailable");
            }
        };
        $nested = new ModelRouter(
            [$first, $second],
            $nestedStrategy,
        );
        $opening = new class extends Model {
            public function __construct()
            {
                parent::__construct(["modelId" => "opening"]);
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                throw new ModelException("opening failed");
            }
        };
        $router = new ModelRouter([$opening, $nested, $backup]);
        $result = $router->streamAggregated([Message::user("hi")]);
        iterator_to_array($result, false);

        self::assertSame("backup", $result->getReturn()->message->text());
        self::assertSame(0, $first->calls);
        self::assertSame(0, $second->calls);
        self::assertSame(1, $backup->calls);
    }

    public function testSelectedModelSuppliesTheContextWindow(): void
    {
        $wide = $this->namedModel("wide", 8000);
        $narrow = $this->namedModel("narrow", 1000);
        $strategy = new class implements RoutingStrategy {
            public function select(RoutingContext $context): RoutingCandidate
            {
                return $context->candidates[1];
            }
        };
        $router = new ModelRouter(
            [
                new RoutingCandidate($wide, "wide"),
                new RoutingCandidate($narrow, "narrow"),
            ],
            $strategy,
        );
        $router->prepareModelCall(
            [Message::user("hi")],
            new StreamOptions(invocationId: "invocation-1"),
        );

        self::assertSame("narrow", $router->modelId());
        self::assertSame(1000, $router->contextWindowLimit());
        $decorator = new class ($router) extends ModelDecorator {
            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                yield from $this->inner->stream($messages, $options);
            }
        };
        $decorator->prepareModelCall(
            [Message::user("hi")],
            new StreamOptions(invocationId: "invocation-1"),
        );
        self::assertSame(1000, $decorator->contextWindowLimit());
    }

    public function testConstructionRejectsEmptyDuplicatesStatefulAndBadMetadata(): void
    {
        $model = $this->namedModel("one");
        try {
            new ModelRouter([]);
            self::fail("An empty router should have been rejected.");
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString(
                "at least one candidate",
                $exception->getMessage(),
            );
        }
        try {
            new ModelRouter([$model, $model]);
            self::fail("A repeated model should have been rejected.");
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString("repeats a model", $exception->getMessage());
        }
        try {
            new ModelRouter([
                new RoutingCandidate($this->namedModel("a"), "same"),
                new RoutingCandidate($this->namedModel("b"), "same"),
            ]);
            self::fail("Duplicate names should have been rejected.");
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString("duplicate candidate name", $exception->getMessage());
        }

        try {
            new RoutingCandidate($this->namedModel("meta"), metadata: ["bad" => INF]);
            self::fail("Non-serializable metadata should have been rejected.");
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString("JSON-serializable", $exception->getMessage());
        }

        $stateful = new class extends Model {
            public function __construct()
            {
                parent::__construct(["modelId" => "stateful"]);
            }

            public function isStateful(): bool
            {
                return true;
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                return [];
            }
        };
        $this->expectException(\InvalidArgumentException::class);
        new ModelRouter([$stateful]);
    }

    public function testClassifierSelectsFromEvidenceAndDeclinesOnABadResult(): void
    {
        $classifier = new ScriptedModel([
            Events::text('{"selected_candidate_index":1}'),
        ]);
        $primary = new ScriptedModel([Events::text("primary")]);
        $backup = new ScriptedModel([Events::text("backup")]);
        $router = new ModelRouter(
            [
                new RoutingCandidate($primary, "small", "handles short notes"),
                new RoutingCandidate($backup, "large", "handles long analysis"),
            ],
            new ClassifierStrategy($classifier),
        );
        $result = $router->streamAggregated([
            Message::assistant("earlier"),
            Message::user([
                new TextBlock("compare these"),
                new ImageBlock("png", ["bytes" => "x"]),
                new GuardContentBlock(text: ["text" => "secret"]),
            ]),
        ], new StreamOptions(systemPrompt: [
            new TextBlock("be careful"),
            new CachePointBlock(),
        ]));
        iterator_to_array($result, false);

        self::assertSame("backup", $result->getReturn()->message->text());
        self::assertSame(0, $primary->calls);
        self::assertSame(1, $backup->calls);
        self::assertSame(1, $classifier->calls);

        $single = new ModelRouter(
            [$primary],
            new ClassifierStrategy($classifier),
        );
        $singleResult = $single->streamAggregated([Message::user("hi")]);
        iterator_to_array($singleResult, false);
        self::assertSame(1, $classifier->calls);

        $invalid = new ScriptedModel([Events::text("not json")]);
        $fallback = new ModelRouter(
            [$primary, $backup],
            new ClassifierStrategy($invalid),
        );
        $fallbackResult = $fallback->streamAggregated([Message::user("hi")]);
        iterator_to_array($fallbackResult, false);
        self::assertSame("primary", $fallbackResult->getReturn()->message->text());

        $slow = new ScriptedModel([
            Events::text('{"selected_candidate_index":1}'),
        ]);
        $timedPrimary = new ScriptedModel([Events::text("primary")]);
        $timedBackup = new ScriptedModel([Events::text("backup")]);
        $timed = new ModelRouter(
            [$timedPrimary, $timedBackup],
            new ClassifierStrategy($slow, timeout: 1.0e-9),
        );
        $timedResult = $timed->streamAggregated([Message::user("hi")]);
        iterator_to_array($timedResult, false);
        self::assertSame("primary", $timedResult->getReturn()->message->text());
        self::assertSame(1, $slow->calls);
        self::assertSame(1, $timedPrimary->calls);
        self::assertSame(0, $timedBackup->calls);
    }

    public function testClassifierDeclinesAfterAFailureAttempt(): void
    {
        $classifier = new ScriptedModel([
            Events::text('{"selected_candidate_index":1}'),
        ]);
        $candidate = new RoutingCandidate($this->namedModel("only"), "only");
        $selected = (new ClassifierStrategy($classifier))->select(new RoutingContext(
            messages: [Message::user("hi")],
            systemPrompt: null,
            toolSpecs: [],
            candidates: [$candidate, new RoutingCandidate($this->namedModel("other"), "other")],
            attempts: [new RoutingAttempt($candidate, new \RuntimeException("failed"))],
        ));

        self::assertNull($selected);
        self::assertSame(0, $classifier->calls);
    }

    public function testClassifierBoundsRequestTextAndRejectsOversizedEvidence(): void
    {
        $seen = new \stdClass();
        $seen->text = "";
        $seen->prompt = "";
        $classifier = new class ($seen) extends Model {
            public function __construct(private \stdClass $seen)
            {
                parent::__construct(["modelId" => "classifier"]);
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                $this->seen->text = $messages[0]->text();
                $this->seen->prompt = is_string($options?->systemPrompt)
                    ? $options->systemPrompt
                    : "";
                yield from Events::text('{"selected_candidate_index":0}');
            }
        };
        $strategy = new ClassifierStrategy(
            $classifier,
            maxMessageChars: 80,
            maxAgentInstructionsChars: 20,
        );
        $strategy->select(new RoutingContext(
            messages: [Message::user([
                new TextBlock("compare these"),
                new ImageBlock("png", ["bytes" => "x"]),
                new GuardContentBlock(text: ["text" => "secret"]),
            ])],
            systemPrompt: [new TextBlock("be careful"), new CachePointBlock()],
            toolSpecs: [],
            candidates: [
                new RoutingCandidate($this->namedModel("only"), "only", "a<b"),
                new RoutingCandidate($this->namedModel("other"), "other"),
            ],
        ));

        self::assertStringContainsString("compare these", $seen->text);
        self::assertStringContainsString("[Image]", $seen->text);
        self::assertStringContainsString("[Guarded content]", $seen->text);
        self::assertStringContainsString("\\u003c", $seen->prompt);
        $decoded = json_decode($this->contextJson($seen->prompt), true);
        self::assertIsArray($decoded);
        self::assertSame("be careful", $decoded["agent_instructions"]);

        $strategy = new ClassifierStrategy(
            $classifier,
            maxMessageChars: 40,
            maxAgentInstructionsChars: 20,
        );
        $strategy->select(new RoutingContext(
            messages: [Message::user(str_repeat("A", 30) . str_repeat("B", 30))],
            systemPrompt: [new TextBlock(str_repeat("S", 40)), new CachePointBlock()],
            toolSpecs: [],
            candidates: [
                new RoutingCandidate($this->namedModel("only"), "only"),
                new RoutingCandidate($this->namedModel("other"), "other"),
            ],
        ));

        self::assertStringContainsString(
            "\n...[content omitted for routing]...\n",
            $seen->text,
        );
        $truncated = json_decode($this->contextJson($seen->prompt), true);
        self::assertIsArray($truncated);
        self::assertSame(20, mb_strlen((string) $truncated["agent_instructions"]));

        $oversized = new ClassifierStrategy(
            $classifier,
            maxCandidateChars: 8,
        );
        $this->expectException(\InvalidArgumentException::class);
        $oversized->select(new RoutingContext(
            messages: [Message::user("hi")],
            systemPrompt: null,
            toolSpecs: [],
            candidates: [
                new RoutingCandidate($this->namedModel("left"), "left", "too much evidence"),
                new RoutingCandidate($this->namedModel("right"), "right"),
            ],
        ));
    }

    private function namedModel(string $modelId, int $window = 4000): Model
    {
        return new class ($modelId, $window) extends Model {
            public function __construct(string $modelId, int $window)
            {
                parent::__construct([
                    "modelId" => $modelId,
                    "contextWindowLimit" => $window,
                ]);
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                yield from Events::text($this->modelId() ?? "");
            }
        };
    }

    private function contextJson(string $prompt): string
    {
        $start = strpos($prompt, "<untrusted_classification_context>\n");
        $end = strpos($prompt, "\n</untrusted_classification_context>");
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $json = substr(
            $prompt,
            $start + strlen("<untrusted_classification_context>\n"),
            $end - ($start + strlen("<untrusted_classification_context>\n")),
        );

        return str_replace(
            ["\\u0026", "\\u003c", "\\u003e"],
            ["&", "<", ">"],
            $json,
        );
    }
}
