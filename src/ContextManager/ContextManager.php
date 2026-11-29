<?php

declare(strict_types=1);

namespace Strands\ContextManager;

use InvalidArgumentException;
use Strands\Agent\Agent;
use Strands\ContextManager\Agentic\AgenticContextTools;
use Strands\ContextManager\Agentic\ContextStatusInjection;
use Strands\ContextManager\Strategies\DeferredToolLoadingStrategy;
use Strands\Conversation\ConversationManager;
use Strands\Conversation\NullConversationManager;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\ContextManager\Strategies\EmergencyTruncateStrategy;
use Strands\Exceptions\ContextWindowOverflowException;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\MessageAddedEvent;
use Strands\Middleware\MiddlewareStages;
use Strands\Models\Model;
use Strands\Models\ModelRequest;
use Strands\Models\StreamOptions;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;
use Strands\Storage\Storage;
use Strands\Tools\Tool;

/**
 * Manages context reduction for an agent's conversation.
 *
 * On context overflow, runs the strategy pipeline (offload, summarize, emergency truncate).
 * The emergency truncation is always appended as the final strategy — it recomputes
 * utilization and only fires if the window is still overflowing after user strategies.
 *
 * Configured through the Agent's contextManager parameter — pass a preset string
 * ('auto', 'agentic') or a ContextManagerConfig; the Agent constructs and registers
 * the manager. When present, it owns overflow recovery and proactive compression —
 * no separate ConversationManager is needed.
 */
final class ContextManager implements Plugin, RuntimePlugin
{
    /** @var list<Tool> */
    private array $registeredTools = [];

    public const AUTO_TRUNCATE_THRESHOLD = 1500;

    public const AGENTIC_TRUNCATE_THRESHOLD = 8000;

    public const TRUNCATE_PREVIEW_TOKENS = 750;

    public const AUTO_SUMMARIZE_UTILIZATION = 0.85;

    public const PRESETS = ['auto', 'agentic'];

    /** @var list<ContextStrategy> */
    private readonly array $strategies;

    private readonly ?DeferredToolLoadingStrategy $deferredTools;

    private ?Stash $stash = null;

    private bool $stashIsDurable = false;

    private readonly bool $stashDisabled;

    private readonly ?Storage $stashExplicitStorage;

    private readonly bool $enableRetrievalTool;

    /** @var array<string, bool> */
    private array $retrievalToolUseIds = [];

    private bool $backfillDone = false;

    private int $overflowRetries = 0;

    private readonly string $preset;

    /**
     * @param list<ContextStrategy|string>|null $strategies Ordered pipeline of context
     *   reduction strategies. Accepts concrete strategies and/or preset name strings.
     * @param ArchiveConfig|bool|null $stash Deprecated name for archive.
     * @param string|null $preset Internal resolution marker ('auto' or 'agentic')
     *   set by fromStrategy; user-constructed instances resolve to 'auto' with the
     *   default pipeline and 'custom' otherwise.
     * @param ArchiveConfig|bool|null $archive Context archive storage and retrieval settings.
     */
    public function __construct(
        ?array $strategies = null,
        ArchiveConfig|bool|null $stash = null,
        ?string $preset = null,
        ArchiveConfig|bool|null $archive = null,
    ) {
        if ($strategies !== null) {
            $userStrategies = StrategyPresets::resolveStrategies($strategies);
        } else {
            $userStrategies = [
                Offload::truncate(OffloadTarget::ToolResults, new TruncateConfig(previewTokens: self::TRUNCATE_PREVIEW_TOKENS))
                    ->when(threshold: self::AUTO_TRUNCATE_THRESHOLD),
                Offload::summarize(OffloadTarget::Any)
                    ->when(utilization: self::AUTO_SUMMARIZE_UTILIZATION, preserveRecent: 4),
            ];
        }
        $deferred = array_values(array_filter($userStrategies, static fn (ContextStrategy $strategy): bool =>
            $strategy instanceof DeferredToolLoadingStrategy));
        if (count($deferred) > 1) {
            throw new InvalidArgumentException('ContextManager accepts one deferred tool loading strategy.');
        }
        $this->deferredTools = $deferred[0] ?? null;
        $this->strategies = [...$userStrategies, new EmergencyTruncateStrategy()];

        $archive ??= $stash;
        $archiveConfig = $archive instanceof ArchiveConfig ? $archive : null;
        $this->stashDisabled = $archive === false;
        $this->stashExplicitStorage = $archiveConfig?->storage;
        $this->enableRetrievalTool = $archive !== false && ($archiveConfig->retrievalTool ?? true);
        $this->preset = $preset ?? ($strategies === null ? 'auto' : 'custom');
    }

    public function name(): string
    {
        return 'strands:context-manager';
    }

    public function decorateModel(Model $model): Model
    {
        return $model;
    }

    /** @internal */
    public function callTools(Agent $agent, Model $model, StreamOptions $options, bool $record = false): StreamOptions
    {
        return $this->deferredTools?->callTools($agent, $model, $options, $record) ?? $options;
    }

    /** @internal */
    public function isDeferredToolLoader(?Tool $tool): bool
    {
        return $tool !== null && $this->deferredTools?->loader() === $tool;
    }

    /** The resolved preset name: 'auto', 'agentic', or 'custom'. */
    public function preset(): string
    {
        return $this->preset;
    }

    /** The context archive once the agent has initialized, or null when disabled. */
    public function archive(): ?Archive
    {
        return $this->stash;
    }

    /** @deprecated Use archive(). */
    public function stash(): ?Stash
    {
        return $this->stash;
    }

    /** Whether the archive is backed by durable storage that survives process restarts. */
    public function archiveIsDurable(): bool
    {
        return $this->stashIsDurable;
    }

    /** @deprecated Use archiveIsDurable(). */
    public function stashIsDurable(): bool
    {
        return $this->archiveIsDurable();
    }

    /**
     * Resolve a contextManager parameter value into a ContextManager instance.
     *
     * @param string|ContextManagerConfig|self|bool|null $strategy A preset string,
     *   config, ContextManager instance, false, or null.
     *
     * @throws InvalidArgumentException When $strategy is an unknown preset string or
     *   an otherwise unsupported value.
     */
    public static function fromStrategy(
        string|ContextManagerConfig|self|bool|null $strategy,
    ): ?self {
        if ($strategy === false || $strategy === null) {
            return null;
        }
        if ($strategy instanceof self) {
            return $strategy;
        }
        if ($strategy === 'auto') {
            return new self();
        }
        if ($strategy === 'agentic') {
            return new self(
                [
                    Offload::truncate(OffloadTarget::ToolResults, new TruncateConfig(previewTokens: self::TRUNCATE_PREVIEW_TOKENS))
                        ->when(threshold: self::AGENTIC_TRUNCATE_THRESHOLD),
                    Offload::summarize(OffloadTarget::Any)
                        ->when(utilization: 1.0, preserveRecent: 4),
                ],
                preset: 'agentic',
            );
        }
        if (is_string($strategy)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown context_manager preset: "%s". Valid presets: %s',
                $strategy,
                implode(', ', array_map(
                    static fn (string $preset): string => "'" . $preset . "'",
                    self::PRESETS,
                )),
            ));
        }
        if ($strategy instanceof ContextManagerConfig) {
            return new self($strategy->strategies, $strategy->stash, archive: $strategy->archive);
        }
        throw new InvalidArgumentException(sprintf(
            "Unsupported context_manager value: %s. Supported: 'auto', 'agentic',"
            . ' ContextManagerConfig, ContextManager instance, or False',
            var_export($strategy, true),
        ));
    }

    /**
     * Resolve the conversation manager given the contextManager facade value.
     *
     * When contextManager is null, falls back to the default SlidingWindowConversationManager.
     * When contextManager is false but a conversation manager was given, the user manager
     * wins. Otherwise the ContextManager owns all context reduction and the conversation
     * manager is a no-op internally; a co-provided conversation manager is intentionally
     * ignored (upstream warns about it — there is no logger here, so the behavior is
     * documented instead of emitting a warning).
     *
     * @param string|ContextManagerConfig|self|bool|null $contextManager The facade value.
     */
    public static function resolveConversationManager(
        string|ContextManagerConfig|self|bool|null $contextManager,
        ?ConversationManager $conversationManager,
    ): ConversationManager {
        if ($contextManager === null) {
            return $conversationManager ?? new SlidingWindowConversationManager();
        }
        if ($contextManager === false) {
            return $conversationManager ?? new NullConversationManager();
        }

        return new NullConversationManager();
    }

    /** Register strategy hooks for proactive compression and overflow recovery. */
    public function initialize(Agent $agent): void
    {
        $this->registeredTools = [];
        if (!$this->stashDisabled) {
            $storage = $this->stashExplicitStorage ?? $agent->storage();
            $this->stashIsDurable = !$storage->isEphemeral();
            // Upstream uses the session id when present, otherwise a random 8-hex id — never null.
            // Only explicit stash storage may use a caller-scoped shared root.
            $this->stash = new Stash(
                $storage,
                $agent->sessionId() ?? bin2hex(random_bytes(4)),
                $agent->id(),
                customStashNamespace: $this->stashExplicitStorage !== null,
            );
        }

        if ($this->stash !== null) {
            $agent->addHook(MessageAddedEvent::class, function (object $event): void {
                if (!$event instanceof MessageAddedEvent) {
                    return;
                }
                foreach (RetrievalTool::retrievalToolUseIds($event->message) as $toolUseId) {
                    $this->retrievalToolUseIds[$toolUseId] = true;
                }
                $this->stash?->storeMessage($event->message, array_keys($this->retrievalToolUseIds));
            });
        }

        if ($this->stash !== null && $this->enableRetrievalTool) {
            $this->registeredTools[] = RetrievalTool::create($this->stash);
        }
        if ($this->deferredTools !== null) {
            $loader = $this->deferredTools->loader();
            if ($agent->toolRegistry()->get($loader->name()) !== null) {
                throw new InvalidArgumentException('A tool already uses the deferred tool loader name ' . $loader->name() . '.');
            }
            $this->registeredTools[] = $loader;
        }

        if ($this->preset === 'agentic') {
            $this->registeredTools = [...$this->registeredTools, ...AgenticContextTools::all()];
            // On the invokeModel input stage (upstream `InvokeModelStage.Input`), not on a
            // BeforeModelCallEvent hook: the stage context carries a copy of the messages,
            // so the per-call block reaches the model without touching agent history, and
            // the window reported is the one of the model that handles the call — which is
            // what a routing middleware registered earlier on the same stage selects.
            $agent->addMiddleware(
                MiddlewareStages::invokeModel()->input(),
                ContextStatusInjection::create(),
            );
        }
        $agent->toolRegistry()->add($this->registeredTools);

        foreach ($this->strategies as $strategy) {
            if ($strategy instanceof AgentAwareStrategy) {
                $strategy->init($agent, $this->stash);
            }
        }

        $agent->addHook(BeforeModelCallEvent::class, function (object $event): void {
            if (!$event instanceof BeforeModelCallEvent) {
                return;
            }
            $acted = $this->runStrategies($event->agent, $event->projectedInputTokens, request: $event->request);
            if ($acted) {
                // Write back so the current model call uses the reduced list.
                $event->messages = $event->agent->messages();
            }
        });

        $agent->addHook(AfterModelCallEvent::class, function (object $event): void {
            if (!$event instanceof AfterModelCallEvent) {
                return;
            }
            if (!$event->error instanceof ContextWindowOverflowException) {
                $this->overflowRetries = 0;

                return;
            }
            if ($this->overflowRetries >= 3) {
                $this->overflowRetries = 0;

                return;
            }
            $acted = $this->runStrategies($event->agent, overflow: true);
            if (!$acted) {
                // Upstream logs "no strategy made progress, skipping retry"; there is
                // no logger here, so the retry is silently skipped instead.
                return;
            }
            $this->overflowRetries++;
            $event->retry = true;
        });
    }

    /** @return list<Tool> */
    public function registeredTools(): array
    {
        return $this->registeredTools;
    }

    /**
     * Stash any messages already on the agent that were not seen by the hook.
     *
     * Covers Agent(messages: [...]) and session restore, which bypass MessageAddedEvent.
     * Existing entries are kept: after a restore the stash holds the originals, while the
     * matching messages on the agent may already be offloaded previews.
     */
    private function backfillStash(Agent $agent): void
    {
        if ($this->backfillDone || $this->stash === null) {
            return;
        }
        $this->backfillDone = true;
        $skipIds = array_keys($this->retrievalToolUseIds);
        foreach ($agent->messages() as $message) {
            try {
                $this->stash->storeMessage($message, $skipIds, keepExisting: true);
            } catch (\Throwable) {
                // Upstream logs a warning and continues with the next message.
            }
        }
    }

    /**
     * Run the strategy pipeline, recomputing utilization after each acting strategy.
     *
     * When any strategy has already acted, the emergency truncation's overflow flag is
     * cleared first so it only fires on genuinely stuck windows (recomputed utilization).
     *
     * @return bool Whether any strategy made changes that were written back to the agent.
     */
    private function runStrategies(
        Agent $agent,
        ?int $precomputedInputTokens = null,
        bool $overflow = false,
        ?StreamOptions $request = null,
    ): bool {
        $this->backfillStash($agent);
        $messages = $agent->messages();
        $model = $agent->model();
        $latest = $agent->lastModelCallOptions();
        $request ??= $latest ?? $this->callTools($agent, $model, new StreamOptions(
            systemPrompt: $agent->systemPrompt(),
            toolSpecs: $agent->toolRegistry()->specs(),
        ));
        $inputTokens = $precomputedInputTokens;
        if ($inputTokens === null) {
            try {
                $inputTokens = ModelRequest::countTokens($model, $messages, $request);
            } catch (\Throwable) {
                // Upstream: "token counting failed, skipping strategies".
                return false;
            }
        }

        $context = new ContextState(
            $messages,
            $agent,
            $model->estimateUtilization($inputTokens),
            $overflow,
            $this->stash,
            $latest ?? $request,
        );

        $anyActed = false;
        foreach ($this->strategies as $strategy) {
            try {
                if ($strategy instanceof EmergencyTruncateStrategy && $anyActed) {
                    $context->overflow = false;
                }
                $acted = $strategy->apply($context);
                if ($acted) {
                    $anyActed = true;
                    try {
                        $recounted = ModelRequest::countTokens($model, $context->messages, $request);
                    } catch (\Throwable) {
                        $recounted = null;
                    }
                    if ($recounted !== null) {
                        $context->utilization = $model->estimateUtilization($recounted);
                    }
                }
            } catch (\Throwable) {
                // Upstream logs "strategy failed, continuing" and keeps the pipeline running.
                continue;
            }
        }

        if ($agent->messages() !== $messages) {
            return false;
        }
        if ($anyActed) {
            // PHP's write-back for upstream's in-place list mutation: setMessages assigns
            // tracking IDs to any inserted marker messages and syncs non-lifecycle session
            // managers (a no-op for snapshot-based session managers).
            $agent->setMessages(array_values($context->messages));
        }

        return $anyActed;
    }
}
