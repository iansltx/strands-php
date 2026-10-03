<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Conversation\NullConversationManager;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\ContextManager\ContextManager;
use Strands\ContextManager\ContextManagerConfig;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\ContextStrategy;
use Strands\ContextManager\Offload;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\RetrievalTool;
use Strands\ContextManager\Stash;
use Strands\ContextManager\StashConfig;
use Strands\ContextManager\Strategies\EmergencyTruncateStrategy;
use Strands\ContextManager\Strategies\SummarizeStrategy;
use Strands\ContextManager\Strategies\TruncateStrategy;
use Strands\Exceptions\ConfigurationException;
use Strands\Exceptions\ContextWindowOverflowException;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\HookRegistry;
use Strands\Hooks\MessageAddedEvent;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Models\StreamOptions;
use Strands\Storage\AbstractStorage;
use Strands\Storage\InMemoryStorage;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\OverflowStreamingModel;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tests\Fixtures\TokenCountingModel;

final class UpstreamContextManagerTest extends TestCase
{
    public function testFromStrategyNoneAndFalseReturnNull(): void
    {
        self::assertNull(ContextManager::fromStrategy(null));
        self::assertNull(ContextManager::fromStrategy(false));
    }

    public function testFromStrategyPresetsResolveWithTrackedPresets(): void
    {
        $auto = ContextManager::fromStrategy('auto');
        self::assertInstanceOf(ContextManager::class, $auto);
        self::assertSame('auto', $auto->preset());
        self::assertCount(3, $this->strategiesOf($auto));

        $agentic = ContextManager::fromStrategy('agentic');
        self::assertInstanceOf(ContextManager::class, $agentic);
        self::assertSame('agentic', $agentic->preset());
        self::assertCount(3, $this->strategiesOf($agentic));
    }

    public function testFromStrategyInstanceReturnsItself(): void
    {
        $manager = new ContextManager();
        self::assertSame($manager, ContextManager::fromStrategy($manager));
    }

    public function testFromStrategyConfigResolvesStrategiesAndStash(): void
    {
        $config = new ContextManagerConfig(
            [Offload::drop(OffloadTarget::Any)->when(threshold: 500)],
            new StashConfig(storage: new InMemoryStorage(), retrievalTool: false),
        );
        $manager = ContextManager::fromStrategy($config);
        self::assertInstanceOf(ContextManager::class, $manager);
        self::assertSame('custom', $manager->preset());

        $strategies = $this->strategiesOf($manager);
        self::assertCount(2, $strategies);
        self::assertSame('offload:drop', $strategies[0]->name());
        self::assertInstanceOf(EmergencyTruncateStrategy::class, $strategies[1]);

        // A config without strategies falls back to the auto pipeline.
        $defaultConfig = ContextManager::fromStrategy(new ContextManagerConfig());
        self::assertInstanceOf(ContextManager::class, $defaultConfig);
        self::assertSame('auto', $defaultConfig->preset());
        self::assertCount(3, $this->strategiesOf($defaultConfig));
    }

    public function testFromStrategyUnknownPresetThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown context_manager preset: "manual". Valid presets: \'auto\', \'agentic\'');
        ContextManager::fromStrategy('manual');
    }

    public function testFromStrategyUnsupportedValueThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "Unsupported context_manager value: true. Supported: 'auto', 'agentic',"
            . ' ContextManagerConfig, ContextManager instance, or False',
        );
        ContextManager::fromStrategy(true);
    }

    public function testResolveConversationManagerMatrix(): void
    {
        $userManager = new SlidingWindowConversationManager();

        self::assertInstanceOf(SlidingWindowConversationManager::class, ContextManager::resolveConversationManager(null, null));
        self::assertSame($userManager, ContextManager::resolveConversationManager(null, $userManager));
        self::assertInstanceOf(NullConversationManager::class, ContextManager::resolveConversationManager(false, null));
        self::assertSame($userManager, ContextManager::resolveConversationManager(false, $userManager));
        self::assertInstanceOf(NullConversationManager::class, ContextManager::resolveConversationManager('auto', null));

        $contextManager = new ContextManager();
        self::assertNotInstanceOf(
            SlidingWindowConversationManager::class,
            ContextManager::resolveConversationManager($contextManager, $userManager),
        );
    }

    public function testAutoPresetDefaultStrategyPipeline(): void
    {
        $manager = new ContextManager();
        $strategies = $this->strategiesOf($manager);

        self::assertCount(3, $strategies);
        $truncate = $strategies[0];
        self::assertInstanceOf(TruncateStrategy::class, $truncate);
        self::assertSame('offload:truncate', $truncate->name());
        self::assertSame(OffloadTarget::ToolResults, $truncate->target());
        self::assertSame(ContextManager::AUTO_TRUNCATE_THRESHOLD, $truncate->threshold());
        self::assertSame(ContextManager::TRUNCATE_PREVIEW_TOKENS, $truncate->config()->previewTokens);

        $summarize = $strategies[1];
        self::assertInstanceOf(SummarizeStrategy::class, $summarize);
        self::assertSame('offload:summarize', $summarize->name());
        self::assertSame(OffloadTarget::Any, $summarize->target());
        self::assertSame(ContextManager::AUTO_SUMMARIZE_UTILIZATION, $summarize->utilizationThreshold());
        self::assertSame(4.0, $summarize->preserveRecent());

        self::assertInstanceOf(EmergencyTruncateStrategy::class, $strategies[2]);
        self::assertSame('auto', $manager->preset());
    }

    public function testAgenticPresetStrategyPipeline(): void
    {
        $manager = ContextManager::fromStrategy('agentic');
        self::assertInstanceOf(ContextManager::class, $manager);
        $strategies = $this->strategiesOf($manager);

        self::assertCount(3, $strategies);
        $truncate = $strategies[0];
        self::assertInstanceOf(TruncateStrategy::class, $truncate);
        self::assertSame(ContextManager::AGENTIC_TRUNCATE_THRESHOLD, $truncate->threshold());
        self::assertSame(ContextManager::TRUNCATE_PREVIEW_TOKENS, $truncate->config()->previewTokens);

        $summarize = $strategies[1];
        self::assertInstanceOf(SummarizeStrategy::class, $summarize);
        self::assertSame(1.0, $summarize->utilizationThreshold());
        self::assertSame(4.0, $summarize->preserveRecent());

        self::assertInstanceOf(EmergencyTruncateStrategy::class, $strategies[2]);
    }

    public function testCustomStrategiesAppendEmergencyTruncate(): void
    {
        $manager = new ContextManager(strategies: [Offload::drop(OffloadTarget::Any)->when(threshold: 500)]);
        $strategies = $this->strategiesOf($manager);

        self::assertCount(2, $strategies);
        self::assertSame('offload:drop', $strategies[0]->name());
        self::assertInstanceOf(EmergencyTruncateStrategy::class, $strategies[1]);
        self::assertSame('custom', $manager->preset());
    }

    public function testAgentIntegratesConfiguredContextManager(): void
    {
        $manager = new ContextManager();
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), contextManager: $manager));

        $agentContextManager = $agent->contextManager();
        self::assertSame($manager, $agentContextManager);
        self::assertSame(NullConversationManager::class, $agent->takeSnapshot()->conversationManagerClass);
        self::assertNotNull($agentContextManager->stash());
        self::assertFalse($agentContextManager->stashIsDurable());
        self::assertNotNull($agent->toolRegistry()->get(RetrievalTool::NAME));
    }

    public function testAgentResolvesPresetStringsAndConfig(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), contextManager: 'auto'));
        self::assertSame('auto', $agent->contextManager()?->preset());

        $agentic = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), contextManager: 'agentic'));
        self::assertSame('agentic', $agentic->contextManager()?->preset());
    }

    public function testContextManagerFalseLeavesNullManagerAndNullConversationManager(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), contextManager: false));
        self::assertNull($agent->contextManager());
        self::assertSame(NullConversationManager::class, $agent->takeSnapshot()->conversationManagerClass);
        self::assertNull($agent->toolRegistry()->get(RetrievalTool::NAME));
    }

    public function testDefaultConversationManagerStaysSlidingWindowWithoutContextManager(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')])));
        self::assertSame(SlidingWindowConversationManager::class, $agent->takeSnapshot()->conversationManagerClass);
    }

    public function testStatefulModelsRejectContextManagerAndConversationManager(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('stateful model');
        new Agent(new AgentConfig($this->statefulModel(), contextManager: 'auto'));
    }

    public function testStatefulModelsWithConversationManagerAreRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        new Agent(new AgentConfig(
            $this->statefulModel(),
            conversationManager: new SlidingWindowConversationManager(),
        ));
    }

    public function testStatefulModelsWithoutContextOrConversationManagerAreAllowed(): void
    {
        $agent = new Agent(new AgentConfig($this->statefulModel(), contextManager: false));
        self::assertNull($agent->contextManager());
        self::assertSame(NullConversationManager::class, $agent->takeSnapshot()->conversationManagerClass);

        $defaulted = new Agent(new AgentConfig($this->statefulModel()));
        self::assertSame(NullConversationManager::class, $defaulted->takeSnapshot()->conversationManagerClass);
    }

    public function testContextManagerCannotBeRegisteredViaPlugins(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A ContextManager was passed via plugins');
        new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), plugins: [new ContextManager()]));
    }

    public function testStashConfigStorageIsUsedAndControlsDurability(): void
    {
        $durable = $this->durableStorage();
        $manager = new ContextManager(stash: new StashConfig(storage: $durable));
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('ok')]),
            contextManager: $manager,
            sessionId: 'default-session',
        ));

        $stash = $agent->contextManager()?->stash();
        self::assertNotNull($stash);
        self::assertTrue($agent->contextManager()?->stashIsDurable());
        $stash->storeMessage(Message::user('hello'));
        self::assertNotSame([], $durable->list('context/default-session/scopes/agent/agent/'));
    }

    public function testStashConfigControlsRetrievalToolRegistration(): void
    {
        $disabled = new ContextManager(stash: new StashConfig(storage: new InMemoryStorage(), retrievalTool: false));
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), contextManager: $disabled));
        self::assertNull($agent->toolRegistry()->get(RetrievalTool::NAME));
        self::assertNotNull($agent->contextManager()?->stash());
    }

    public function testStashHookStoresMessagesEagerlyAndSkipsRetrievalToolResults(): void
    {
        $manager = new ContextManager(strategies: [], stash: true);
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), contextManager: $manager));

        $this->dispatchEvent($agent, new MessageAddedEvent($agent, Message::user(new TextBlock('plain'))));
        $stash = $manager->stash();
        self::assertNotNull($stash);
        self::assertContains('unknown_0', $stash->list());

        // Tool results for retrieve_context calls themselves must not re-enter the stash.
        $use = Message::assistant(new ToolUseBlock(RetrievalTool::NAME, 'tu-ret', ['reference' => 'unknown_0']));
        $this->dispatchEvent($agent, new MessageAddedEvent($agent, $use));
        $result = Message::user(new ToolResultBlock('tu-ret', 'success', [new TextBlock('retrieved data')]));
        $this->dispatchEvent($agent, new MessageAddedEvent($agent, $result));

        self::assertNotContains('tu-ret_0', $stash->list());
    }

    public function testBackfillStashesPreExistingMessagesKeepingOriginals(): void
    {
        $manager = new ContextManager(strategies: [], stash: true);
        $seeded = new Message(Role::User, [new TextBlock('seed message')], null, 'seed');
        $preview = new Message(Role::User, [
            new ToolResultBlock('pre-tu-1', 'success', [new TextBlock('[Truncated: 1 block, ~7,500 tokens] preview')]),
        ]);
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), messages: [$seeded, $preview], contextManager: $manager));

        $stash = $manager->stash();
        self::assertNotNull($stash);
        $stash->loadSnapshot(['pre-tu-1_0' => ['text' => 'original full result']]);

        $this->dispatchEvent($agent, new BeforeModelCallEvent($agent, $agent->messages()));

        self::assertSame(['text' => 'original full result'], $this->retrieveArray($stash, 'pre-tu-1_0'));
        self::assertSame(['text' => 'seed message'], $this->retrieveArray($stash, 'seed_0'));
    }

    public function testBackfillRunsOnlyOnce(): void
    {
        $manager = new ContextManager(strategies: [], stash: true);
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), messages: [Message::user('seed')], contextManager: $manager));

        $this->dispatchEvent($agent, new BeforeModelCallEvent($agent, $agent->messages()));
        $stash = $manager->stash();
        self::assertNotNull($stash);
        self::assertNotSame([], $stash->list());

        // Swap in a fresh stash: backfill must not store anything into it again.
        $replacement = new Stash(new InMemoryStorage(), 'session-2', 'agent-2');
        $this->setStash($manager, $replacement);
        $this->dispatchEvent($agent, new BeforeModelCallEvent($agent, $agent->messages()));
        self::assertSame([], $replacement->list());
    }

    public function testNoBackfillWhenStashDisabled(): void
    {
        $manager = new ContextManager(strategies: [], stash: false);
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), messages: [Message::user('seed')], contextManager: $manager));

        $this->dispatchEvent($agent, new BeforeModelCallEvent($agent, $agent->messages()));
        self::assertNull($manager->stash());
    }

    public function testStashDurabilityFollowsStorageEphemerality(): void
    {
        $durable = new ContextManager(stash: true);
        new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), storage: $this->durableStorage(), contextManager: $durable));
        self::assertTrue($durable->stashIsDurable());

        $ephemeral = new ContextManager(stash: true);
        new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), contextManager: $ephemeral));
        self::assertFalse($ephemeral->stashIsDurable());
    }

    public function testPipelineTruncatesLargeToolResultDuringInvoke(): void
    {
        $payload = str_repeat('secret-value-', 800);
        $toolResult = new ToolResultBlock('tu-big-1', 'success', [new TextBlock($payload)]);
        $model = new TokenCountingModel(
            static fn (ContentBlock $block): int => spl_object_id($block) === spl_object_id($toolResult) ? 5000 : 1,
            [Events::text('ok')],
        );
        $agent = new Agent(new AgentConfig(
            $model,
            messages: [
                Message::user('hi'),
                Message::assistant(new ToolUseBlock('lookup', 'tu-big-1', [])),
                Message::user($toolResult),
            ],
            contextManager: 'auto',
            retryStrategy: null,
        ));
        self::assertNotNull($agent->toolRegistry()->get(RetrievalTool::NAME));

        self::assertSame('ok', $agent->invoke('go')->text());

        $truncated = null;
        foreach ($agent->messages() as $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolResultBlock && $block->toolUseId === 'tu-big-1') {
                    $truncated = $block;
                }
            }
        }
        self::assertInstanceOf(ToolResultBlock::class, $truncated);
        $text = $truncated->content[0];
        self::assertInstanceOf(TextBlock::class, $text);
        self::assertStringContainsString('[Truncated:', $text->text);
        self::assertStringContainsString('[Stashed] [ref: tu-big-1_0]', $text->text);
        self::assertStringNotContainsString($payload, $text->text);

        $stash = $agent->contextManager()?->stash();
        self::assertNotNull($stash);
        self::assertSame(['text' => $payload], $this->retrieveArray($stash, 'tu-big-1_0'));
    }

    public function testOverflowRetriesWhenAStrategyActs(): void
    {
        $manager = new ContextManager(strategies: [$this->actingStrategy()]);
        $model = new OverflowStreamingModel(1);
        $agent = new Agent(new AgentConfig($model, contextManager: $manager, retryStrategy: null));

        self::assertSame('ok', $agent->invoke('go')->text());
        self::assertSame(2, $model->calls);
    }

    public function testCountTokensFailureSkipsStrategies(): void
    {
        $model = new TokenCountingModel(static fn (): int => throw new \RuntimeException('counting failed'), [Events::text('ok')]);
        $agent = new Agent(new AgentConfig($model, contextManager: 'auto', retryStrategy: null));
        self::assertSame('ok', $agent->invoke('go')->text());

        $event = new AfterModelCallEvent($agent, error: new ContextWindowOverflowException('overflow'));
        $this->dispatchEvent($agent, $event);
        self::assertFalse($event->retry);
    }

    public function testOverflowRetryIsCappedAtThree(): void
    {
        $manager = new ContextManager(strategies: [$this->actingStrategy()]);
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), contextManager: $manager, retryStrategy: null));

        for ($retry = 0; $retry < 3; $retry++) {
            $event = new AfterModelCallEvent($agent, error: new ContextWindowOverflowException('overflow'));
            $this->dispatchEvent($agent, $event);
            self::assertTrue($event->retry);
        }
        $fourth = new AfterModelCallEvent($agent, error: new ContextWindowOverflowException('overflow'));
        $this->dispatchEvent($agent, $fourth);
        self::assertFalse($fourth->retry);
    }

    public function testOverflowRetryCounterResetsOnSuccess(): void
    {
        $manager = new ContextManager(strategies: [$this->actingStrategy()]);
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), contextManager: $manager, retryStrategy: null));

        for ($retry = 0; $retry < 2; $retry++) {
            $event = new AfterModelCallEvent($agent, error: new ContextWindowOverflowException('overflow'));
            $this->dispatchEvent($agent, $event);
            self::assertTrue($event->retry);
        }
        $success = new AfterModelCallEvent($agent);
        $this->dispatchEvent($agent, $success);
        self::assertFalse($success->retry);

        // The full budget of three retries is back after the counter reset.
        for ($retry = 0; $retry < 3; $retry++) {
            $event = new AfterModelCallEvent($agent, error: new ContextWindowOverflowException('overflow'));
            $this->dispatchEvent($agent, $event);
            self::assertTrue($event->retry);
        }
    }

    public function testNoRetryWhenNoStrategyMakesProgress(): void
    {
        $manager = new ContextManager(strategies: [$this->inactiveStrategy()]);
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), contextManager: $manager, retryStrategy: null));

        $event = new AfterModelCallEvent($agent, error: new ContextWindowOverflowException('overflow'));
        $this->dispatchEvent($agent, $event);
        self::assertFalse($event->retry);
    }

    public function testStrategyFailureDoesNotBreakThePipeline(): void
    {
        $manager = new ContextManager(strategies: [$this->failingStrategy(), $this->markerStrategy()]);
        $agent = new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]), contextManager: $manager, retryStrategy: null));

        $this->dispatchEvent($agent, new BeforeModelCallEvent($agent, $agent->messages()));

        $texts = array_map(static fn (Message $message): string => $message->text(), $agent->messages());
        self::assertContains('[ContextReduced]', $texts);
    }

    public function testEmergencyTruncateIsSkippedWhenAnotherStrategyActed(): void
    {
        $manager = new ContextManager(strategies: [$this->actingStrategy()]);
        $agent = new Agent(new AgentConfig(
            new TokenCountingModel(),
            messages: $this->alternating(),
            contextManager: $manager,
            retryStrategy: null,
        ));
        self::assertCount(6, $agent->messages());

        $event = new AfterModelCallEvent($agent, error: new ContextWindowOverflowException('overflow'));
        $this->dispatchEvent($agent, $event);
        self::assertTrue($event->retry, 'The acting strategy must still request a retry.');
        self::assertCount(6, $agent->messages(), 'Emergency truncation must not fire after another strategy acted.');
    }

    public function testEmergencyTruncateFiresWhenOverflowPersists(): void
    {
        $manager = new ContextManager(strategies: [$this->inactiveStrategy()]);
        $agent = new Agent(new AgentConfig(
            new TokenCountingModel(),
            messages: $this->alternating(),
            contextManager: $manager,
            retryStrategy: null,
        ));

        $event = new AfterModelCallEvent($agent, error: new ContextWindowOverflowException('overflow'));
        $this->dispatchEvent($agent, $event);
        self::assertTrue($event->retry, 'Emergency truncation acts on a stuck window.');
        self::assertCount(4, $agent->messages(), 'Emergency truncation dropped the oldest 20% and merged alternation.');
    }

    /**
     * @return list<ContextStrategy>
     */
    private function strategiesOf(ContextManager $manager): array
    {
        $property = new ReflectionProperty(ContextManager::class, 'strategies');
        $value = $property->getValue($manager);
        self::assertIsArray($value);
        /** @var list<ContextStrategy> $value */
        return $value;
    }

    private function setStash(ContextManager $manager, Stash $stash): void
    {
        $property = new ReflectionProperty(ContextManager::class, 'stash');
        $property->setValue($manager, $stash);
    }

    private function dispatchEvent(Agent $agent, object $event): void
    {
        $property = new ReflectionProperty(Agent::class, 'hooks');
        $registry = $property->getValue($agent);
        self::assertInstanceOf(HookRegistry::class, $registry);
        $registry->dispatch($event);
    }

    /** @return array<string, mixed> */
    private function retrieveArray(Stash $stash, string $reference): array
    {
        $value = $stash->retrieve($reference);
        self::assertIsArray($value);
        /** @var array<string, mixed> $value */

        return $value;
    }

    /** @return list<Message> */
    private function alternating(): array
    {
        $messages = [];
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $index => $text) {
            $role = $index % 2 === 0 ? Role::User : Role::Assistant;
            $messages[] = new Message($role, [new TextBlock($text)], null, 'm-' . $index);
        }

        return $messages;
    }

    private function actingStrategy(): ContextStrategy
    {
        return new class implements ContextStrategy {
            public function name(): string
            {
                return 'test:acting';
            }

            public function apply(ContextState $context): bool
            {
                return true;
            }
        };
    }

    private function inactiveStrategy(): ContextStrategy
    {
        return new class implements ContextStrategy {
            public function name(): string
            {
                return 'test:inactive';
            }

            public function apply(ContextState $context): bool
            {
                return false;
            }
        };
    }

    private function failingStrategy(): ContextStrategy
    {
        return new class implements ContextStrategy {
            public function name(): string
            {
                return 'test:failing';
            }

            public function apply(ContextState $context): bool
            {
                throw new \RuntimeException('oops');
            }
        };
    }

    /** A strategy that replaces the whole list with a marker so acting is observable. */
    private function markerStrategy(): ContextStrategy
    {
        return new class implements ContextStrategy {
            public function name(): string
            {
                return 'test:marker';
            }

            public function apply(ContextState $context): bool
            {
                $context->messages = [Message::user('[ContextReduced]')];

                return true;
            }
        };
    }

    private function statefulModel(): Model
    {
        return new class extends Model {
            public function __construct()
            {
                parent::__construct(['modelId' => 'stateful']);
            }

            public function isStateful(): bool
            {
                return true;
            }

            /** @param list<Message> $messages */
            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                return [];
            }
        };
    }

    /** A non-ephemeral in-memory storage, standing in for LocalFileStorage in tests. */
    private function durableStorage(): AbstractStorage
    {
        return new class extends \Strands\Storage\AbstractStorage {
            /** @var array<string, string> */
            private array $data = [];

            public function write(string $key, string $data): void
            {
                $this->data[$key] = $data;
            }

            public function read(string $key): ?string
            {
                return $this->data[$key] ?? null;
            }

            public function delete(string $key): void
            {
                unset($this->data[$key]);
            }

            /** @return list<string> */
            public function list(string $query = ''): array
            {
                $keys = [];
                foreach ($this->data as $key => $_) {
                    if (str_starts_with($key, $query)) {
                        $keys[] = $key;
                    }
                }
                sort($keys, SORT_STRING);

                return $keys;
            }

            public function isEphemeral(): bool
            {
                return false;
            }
        };
    }
}
