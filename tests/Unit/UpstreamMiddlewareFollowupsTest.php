<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\AgentResult;
use Strands\Agent\StateStore;
use Strands\ContextManager\Agentic\ContextStatusInjection;
use Strands\Exceptions\ModelException;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Middleware\InvokeModelContext;
use Strands\Models\Model;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelStreamEvent;
use Strands\Models\Routing\ModelRouter;
use Strands\Models\Routing\RoutingCandidate;
use Strands\Models\Routing\RoutingContext;
use Strands\Models\Routing\RoutingStrategy;
use Strands\Models\StreamOptions;
use Strands\Tests\Fixtures\Events;
use Strands\Tools\FunctionTool;

/**
 * Follow-ups to the middleware integration: the agentic token status runs on the real
 * `invokeModel` input stage, and a `ModelRouter` can register its selection there too.
 */
final class UpstreamMiddlewareFollowupsTest extends TestCase
{
    public function testAgenticStatusReachesTheModelFromTheInvokeModelStage(): void
    {
        $model = $this->recordingModel(
            contextWindowLimit: 200_000,
            inputTokens: 1_500,
            scripts: [Events::text('ok')],
        );
        $agent = new Agent(new AgentConfig($model, contextManager: 'agentic'));

        $agent->invoke('check my context');

        self::assertCount(1, $model->inputs);
        $received = $model->inputs[0];
        $last = $received[count($received) - 1];
        self::assertSame(Role::User, $last->role);
        self::assertCount(2, $last->content);
        $status = $last->content[1];
        self::assertInstanceOf(TextBlock::class, $status);
        // Thousands separators on every count and a one-decimal percentage, byte for byte.
        self::assertSame(
            "\n\n<context-status>\n<used>1,500 / 200,000 tokens (0.8%)</used>\n"
            . '<remaining>~198,500 tokens</remaining>' . "\n</context-status>",
            $status->text,
        );

        // The stage owns a copy: the tracked turn keeps the clean user message.
        self::assertCount(1, $agent->messages()[0]->content);
        self::assertSame('check my context', $agent->messages()[0]->text());
        self::assertNotSame($received, $agent->messages());
    }

    public function testUserRoleLastMessageMovesTheTrailingBlockEstimate(): void
    {
        $model = $this->recordingModel(contextWindowLimit: 1_000, inputTokens: 250);
        $agent = new Agent(new AgentConfig($model));
        $handler = ContextStatusInjection::create();

        $injected = $handler($this->stageContext($agent, $model, [Message::user('u')]));

        self::assertInstanceOf(InvokeModelContext::class, $injected);
        self::assertSame(1, $injected->dynamicTrailingBlocks);
        $last = $injected->messages[0];
        $status = $last->content[1];
        self::assertInstanceOf(TextBlock::class, $status);
        self::assertSame(
            "\n\n<context-status>\n<used>250 / 1,000 tokens (25.0%)</used>\n"
            . '<remaining>~750 tokens</remaining>' . "\n</context-status>",
            $status->text,
        );
    }

    public function testNonUserLastMessageDoesNotMoveTheTrailingBlockEstimate(): void
    {
        $model = $this->recordingModel(contextWindowLimit: 1_000, inputTokens: 250);
        $agent = new Agent(new AgentConfig($model));
        $handler = ContextStatusInjection::create();

        $injected = $handler($this->stageContext(
            $agent,
            $model,
            [Message::user('u'), Message::assistant('reply')],
        ));

        self::assertInstanceOf(InvokeModelContext::class, $injected);
        self::assertSame(0, $injected->dynamicTrailingBlocks);
        $last = $injected->messages[1];
        self::assertCount(2, $last->content);
        $status = $last->content[1];
        self::assertInstanceOf(TextBlock::class, $status);
        self::assertStringStartsWith("\n\n<context-status>", $status->text);
    }

    public function testStatusIsSkippedWithoutAProjectionOrMessages(): void
    {
        $model = $this->recordingModel(contextWindowLimit: 1_000, inputTokens: 250);
        $agent = new Agent(new AgentConfig($model));
        $handler = ContextStatusInjection::create();

        $withoutProjection = $this->stageContext($agent, $model, [Message::user('u')]);
        $withoutProjection->projectedInputTokens = null;
        $handler($withoutProjection);
        self::assertCount(1, $withoutProjection->messages[0]->content);
        self::assertSame(0, $withoutProjection->dynamicTrailingBlocks);

        $empty = $this->stageContext($agent, $model, []);
        $handler($empty);
        self::assertSame([], $empty->messages);
        self::assertSame(0, $empty->dynamicTrailingBlocks);
    }

    public function testStatusWindowFallsBackToTheDefaultLimit(): void
    {
        $model = $this->recordingModel(contextWindowLimit: null, inputTokens: 1_234_567);
        $agent = new Agent(new AgentConfig($model));
        $handler = ContextStatusInjection::create();

        $injected = $handler($this->stageContext(
            $agent,
            $model,
            [Message::user('u')],
            projectedInputTokens: 1_234_567,
        ));

        self::assertInstanceOf(InvokeModelContext::class, $injected);
        $status = $injected->messages[0]->content[1];
        self::assertInstanceOf(TextBlock::class, $status);
        self::assertSame(
            "\n\n<context-status>\n<used>1,234,567 / 200,000 tokens (617.3%)</used>\n"
            . '<remaining>~0 tokens</remaining>' . "\n</context-status>",
            $status->text,
        );
    }

    public function testStatusHandlerRejectsAForeignContext(): void
    {
        $this->expectException(\TypeError::class);

        (ContextStatusInjection::create())('not a stage context');
    }

    public function testStatusReportsTheRoutedModelWindowWhenTheRouterRegistersFirst(): void
    {
        $wide = $this->recordingModel(
            contextWindowLimit: 200_000,
            inputTokens: 1_500,
            scripts: [Events::text('unused')],
            modelId: 'wide',
        );
        $narrow = $this->recordingModel(
            contextWindowLimit: 1_000,
            inputTokens: 1_500,
            scripts: [Events::text('ok')],
            modelId: 'narrow',
        );
        $router = new ModelRouter([$wide, $narrow], $this->secondCandidateStrategy());
        // Passed as a plugin, the router's input handler is registered before the agentic
        // context manager's, so the status block sees the routed model.
        $agent = new Agent(new AgentConfig($router, contextManager: 'agentic', plugins: [$router]));

        $agent->invoke('hello');

        self::assertSame(0, $wide->calls);
        self::assertSame(1, $narrow->calls);
        $received = $narrow->inputs[0];
        $status = $received[count($received) - 1]->content[1];
        self::assertInstanceOf(TextBlock::class, $status);
        self::assertStringContainsString('<used>1,500 / 1,000 tokens (150.0%)</used>', $status->text);
    }

    /**
     * Input handlers run in registration order, and the agentic context manager registers
     * while the agent is constructed. Attaching afterwards therefore leaves the status block
     * reading the router before it has selected, which upstream avoids by initializing the
     * router first. Passing the router in `plugins` is what gets that order.
     */
    public function testAttachingAfterConstructionReportsTheWindowOfTheUnselectedRouter(): void
    {
        $wide = $this->recordingModel(
            contextWindowLimit: 200_000,
            inputTokens: 1_500,
            scripts: [Events::text('unused')],
            modelId: 'wide',
        );
        $narrow = $this->recordingModel(
            contextWindowLimit: 1_000,
            inputTokens: 1_500,
            scripts: [Events::text('ok')],
            modelId: 'narrow',
        );
        $router = new ModelRouter([$wide, $narrow], $this->secondCandidateStrategy());
        $agent = new Agent(new AgentConfig($router, contextManager: 'agentic'));
        $router->attachTo($agent);

        $agent->invoke('hello');

        self::assertSame(1, $narrow->calls);
        $received = $narrow->inputs[0];
        $status = $received[count($received) - 1]->content[1];
        self::assertInstanceOf(TextBlock::class, $status);
        self::assertStringContainsString('/ 200,000 tokens', $status->text);
    }

    public function testSelectionMiddlewareSelectsWhatPrepareModelCallWould(): void
    {
        $wide = $this->recordingModel(contextWindowLimit: 200_000, inputTokens: 10, modelId: 'wide');
        $narrow = $this->recordingModel(contextWindowLimit: 1_000, inputTokens: 10, modelId: 'narrow');
        /** @var array<string, RoutingContext> $seen */
        $seen = [];
        $viaMiddleware = new ModelRouter([$wide, $narrow], $this->recordingStrategy(
            static function (RoutingContext $context) use (&$seen): void {
                $seen['middleware'] = $context;
            },
        ));
        $viaPrepare = new ModelRouter([$wide, $narrow], $this->recordingStrategy(
            static function (RoutingContext $context) use (&$seen): void {
                $seen['prepare'] = $context;
            },
        ));
        $agent = new Agent(new AgentConfig($viaMiddleware));

        $messages = [Message::user('hi')];
        $toolSpecs = $agent->toolRegistry()->specs();
        ($viaMiddleware->selectionMiddleware())($this->stageContext(
            $agent,
            $viaMiddleware,
            $messages,
            systemPrompt: 'be brief',
        ));
        $viaPrepare->prepareModelCall(
            $messages,
            new StreamOptions(systemPrompt: 'be brief', toolSpecs: $toolSpecs, invocationId: 'turn-1'),
        );

        self::assertSame('narrow', $viaMiddleware->modelId());
        self::assertSame($viaPrepare->modelId(), $viaMiddleware->modelId());
        self::assertSame(1_000, $viaMiddleware->contextWindowLimit());
        // Both paths asked the strategy with the same view of the call.
        self::assertEquals($seen['prepare'], $seen['middleware']);
        self::assertSame('be brief', $seen['middleware']->systemPrompt);
        self::assertSame($toolSpecs, $seen['middleware']->toolSpecs);
        self::assertSame([], $seen['middleware']->attempts);
    }

    public function testAttachedRouterKeepsItsSelectionAndFailsOverInsideTheAgent(): void
    {
        $primary = new class extends Model {
            public int $calls = 0;

            public function __construct()
            {
                parent::__construct(['modelId' => 'primary']);
            }

            /** @param list<Message> $messages */
            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                $this->calls++;
                yield new ModelContentBlockDeltaEvent([
                    'type' => 'textDelta',
                    'text' => 'partial',
                ]);
                throw new ModelException('primary failed');
            }
        };
        // Default FallbackStrategy: the declared order opens the invocation, then the
        // failed candidate makes the replacement the healthiest one.
        $backup = $this->recordingModel(
            contextWindowLimit: null,
            inputTokens: 0,
            scripts: [Events::toolUse('echo', 'call-1', '{}'), Events::text('done')],
            modelId: 'backup',
        );
        $router = new ModelRouter([$primary, $backup]);
        $tool = new FunctionTool(
            'echo',
            'Echo.',
            ['type' => 'object'],
            static fn (array $input): string => 'ok',
        );
        $agent = new Agent(new AgentConfig($router, tools: [$tool]));
        $router->attachTo($agent);

        $stream = $agent->stream('work');
        $events = iterator_to_array($stream, false);
        $result = $stream->getReturn();

        self::assertInstanceOf(AgentResult::class, $result);
        self::assertSame('done', $result->lastMessage->text());
        // The failed candidate ran once and the replacement answered the whole tool cycle,
        // so the selection survived the tool result instead of being asked again.
        self::assertSame(1, $primary->calls);
        self::assertSame(2, $backup->calls);
        // Events the failed candidate already emitted stay in the stream, ahead of the
        // replacement's own output.
        $deltas = [];
        foreach ($events as $event) {
            if ($event instanceof ModelContentBlockDeltaEvent && ($event->delta['type'] ?? null) === 'textDelta') {
                $deltas[] = (string) ($event->delta['text'] ?? '');
            }
        }
        self::assertSame(['partial', 'done'], $deltas);
    }

    public function testAttachRejectsARouterTheAgentDoesNotRun(): void
    {
        $router = new ModelRouter([$this->recordingModel(null, 0, [Events::text('routed')])]);
        $agent = new Agent(new AgentConfig(
            $this->recordingModel(null, 0, [Events::text('agent model')]),
        ));

        $this->expectException(\InvalidArgumentException::class);

        $router->attachTo($agent);
    }

    public function testAttachIsIdempotentPerAgent(): void
    {
        $model = $this->recordingModel(
            contextWindowLimit: null,
            inputTokens: 0,
            scripts: [Events::text('only')],
            modelId: 'only',
        );
        $selects = new class implements RoutingStrategy {
            public int $calls = 0;

            public function select(RoutingContext $context): RoutingCandidate
            {
                $this->calls++;

                return $context->candidates[0];
            }
        };
        $router = new ModelRouter([$model], $selects);
        $agent = new Agent(new AgentConfig($router));

        $router->attachTo($agent);
        $router->attachTo($agent);
        self::assertSame('only', $agent->invoke('hi')->text());

        self::assertSame(1, $selects->calls);
        self::assertSame(1, $model->calls);
    }

    public function testSelectionMiddlewareRejectsAForeignContext(): void
    {
        $router = new ModelRouter([$this->recordingModel(null, 0, [Events::text('routed')])]);

        $this->expectException(\TypeError::class);

        ($router->selectionMiddleware())('not a stage context');
    }

    /**
     * @param list<Message> $messages
     * @param string|list<ContentBlock>|null $systemPrompt
     */
    private function stageContext(
        Agent $agent,
        Model $model,
        array $messages,
        string|array|null $systemPrompt = null,
        ?int $projectedInputTokens = 250,
    ): InvokeModelContext {
        return new InvokeModelContext(
            agent: $agent,
            messages: $messages,
            systemPrompt: $systemPrompt,
            toolSpecs: [],
            toolChoice: null,
            invocationState: new StateStore(),
            model: $model,
            projectedInputTokens: $projectedInputTokens,
        );
    }

    /** Always names the second declared candidate. */
    private function secondCandidateStrategy(): RoutingStrategy
    {
        return new class implements RoutingStrategy {
            public function select(RoutingContext $context): RoutingCandidate
            {
                return $context->candidates[1];
            }
        };
    }

    /** Names the second candidate and hands the routing context to `$onSelect`. */
    private function recordingStrategy(\Closure $onSelect): RoutingStrategy
    {
        return new class ($onSelect) implements RoutingStrategy {
            public function __construct(private readonly \Closure $onSelect)
            {
            }

            public function select(RoutingContext $context): RoutingCandidate
            {
                ($this->onSelect)($context);

                return $context->candidates[1];
            }
        };
    }

    /**
     * @param list<list<ModelStreamEvent>> $scripts
     *
     * @return Model&object{
     *     inputs: list<list<Message>>,
     *     options: list<StreamOptions|null>,
     *     calls: int
     * }
     */
    private function recordingModel(
        ?int $contextWindowLimit,
        int $inputTokens,
        array $scripts = [],
        string $modelId = 'scripted',
    ) {
        return new class ($contextWindowLimit, $inputTokens, $scripts, $modelId) extends Model {
            /** @var list<list<Message>> */
            public array $inputs = [];

            /** @var list<StreamOptions|null> */
            public array $options = [];

            public int $calls = 0;

            /** @param list<list<ModelStreamEvent>> $scripts */
            public function __construct(
                ?int $contextWindowLimit,
                private readonly int $inputTokens,
                private readonly array $scripts,
                string $modelId,
            ) {
                parent::__construct([
                    'modelId' => $modelId,
                    'contextWindowLimit' => $contextWindowLimit,
                ]);
            }

            /** @param list<Message> $messages */
            public function countTokens(array $messages, ?StreamOptions $options = null): int
            {
                return $this->inputTokens;
            }

            /**
             * @param list<Message> $messages
             * @return iterable<ModelStreamEvent>
             */
            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                $script = $this->scripts[$this->calls]
                    ?? ($this->scripts !== [] ? $this->scripts[count($this->scripts) - 1] : []);
                $this->inputs[] = $messages;
                $this->options[] = $options;
                $this->calls++;

                yield from $script;
            }
        };
    }
}
