<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\BackgroundTasks\BackgroundTasksConfig;
use Strands\Conversation\ConversationManager;
use Strands\ContextManager\ContextManager;
use Strands\ContextManager\ContextManagerConfig;
use Strands\Handlers\CallbackHandler;
use Strands\Hooks\HookProvider;
use Strands\Mcp\McpClient;
use Strands\Memory\MemoryManager;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Models\BedrockModel;
use Strands\Models\Model;
use Strands\Plugins\InterventionPlugin;
use Strands\Plugins\Plugin;
use Strands\Retry\DefaultModelRetryStrategy;
use Strands\Retry\ModelRetryStrategy;
use Strands\Sandbox\Sandbox;
use Strands\Session\SessionManager;
use Strands\Tools\Tool;
use Strands\Storage\Storage;

final readonly class AgentConfig
{
    /**
     * @param Model|string $model Model instance or Bedrock model ID.
     * @param Model|string|null $auxModel Auxiliary model; null follows the current main model.
     *   Component-specific models take precedence. ModelRouter is not accepted here.
     * @param Sandbox|null $sandbox Execution environment; null creates a per-agent host default with no isolation.
     * @param list<Message> $messages
     * @param list<Tool|callable|AgentBase|McpClient|iterable<mixed>> $tools
     * @param string|list<ContentBlock>|null $systemPrompt
     * @param array<string, mixed> $appState
     * @param array<string, mixed> $modelState
     * @param list<Plugin> $plugins
     * @param list<InterventionPlugin> $interventions
     * @param string|ContextManagerConfig|ContextManager|bool|null $contextManager Context
     *   reduction: a preset name ('auto', 'agentic'), a config, an existing instance, or
     *   false to disable. When set it owns context reduction and replaces the conversation
     *   manager with a no-op.
     * @param list<HookProvider>|array<class-string, callable(object): void> $hooks
     * @param string|array<string, mixed>|null $structuredOutputSchema Default JSON Schema or DTO class-string.
     */
    public function __construct(
        public Model|string $model = BedrockModel::DEFAULT_MODEL_ID,
        public array $messages = [],
        public array $tools = [],
        public string|array|null $systemPrompt = null,
        public array $appState = [],
        public array $modelState = [],
        public ?ConversationManager $conversationManager = null,
        public string|ContextManagerConfig|ContextManager|bool|null $contextManager = null,
        public bool $displayOutput = false,
        public string $name = "Strands Agent",
        public string $id = "agent",
        public ?string $description = null,
        public int $maxIterations = 20,
        public ?SessionManager $sessionManager = null,
        public array $plugins = [],
        public bool $autoLoadSession = true,
        public bool $autoSaveSession = true,
        public string $autoSessionSnapshotId = "__latest__",
        public ?CallbackHandler $callbackHandler = null,
        public array $hooks = [],
        public ?ModelRetryStrategy $retryStrategy = new DefaultModelRetryStrategy(),
        public ?ToolExecutor $toolExecutor = null,
        public ?Storage $storage = null,
        public ?string $sessionId = null,
        public ?MemoryManager $memoryManager = null,
        public bool $checkpointing = false,
        public ConcurrentInvocationMode $concurrentInvocationMode = ConcurrentInvocationMode::Throw,
        public Model|string|null $auxModel = null,
        public ?Sandbox $sandbox = null,
        public bool|BackgroundTasksConfig $backgroundTasks = false,
        public array $interventions = [],
        public bool $sortTools = false,
        public string|array|null $structuredOutputSchema = null,
    ) {
    }
}
