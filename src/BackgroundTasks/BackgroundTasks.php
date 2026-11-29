<?php

declare(strict_types=1);

namespace Strands\BackgroundTasks;

use Amp\CancelledException;
use Strands\Agent\Agent;
use Strands\Agent\ContinuationInput;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\ContinuationHost;
use Strands\Interrupt\InterruptException;
use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Middleware\InvokeModelContext;
use Strands\Middleware\MiddlewareStages;
use Strands\Runtime\CancellationBridge;
use Strands\Session\SessionCodec;
use Strands\Tools\AgentTool;
use Strands\Tools\FunctionTool;
use Strands\Tools\StructuredOutputTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolSpec;

use function Amp\delay;

/** @internal Connects task scheduling to the model, tool, and continuation lifecycle. */
final class BackgroundTasks
{
    private const string STATE_KEY = 'strands.background_tasks';
    private const string FLAG = '_background_execution';
    private const array UNSUPPORTED = [
        'summarize_context', 'truncate_context', 'pin_context', 'handoff_to_agent', 'share_context', 'strands_stop',
    ];
    private const array COMPOSITE_SCHEMA_KEYS = ['$ref', 'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else'];

    public readonly InProcessTaskManager $manager;

    /** @var array<string, true> */
    private array $delivering = [];

    public function __construct(private readonly Agent $agent, public readonly BackgroundTasksConfig $config)
    {
        $this->manager = new InProcessTaskManager($config->maxConcurrency, $config->timeoutSeconds, $this->persist(...));
        $registry = $agent->toolRegistry();
        if ($registry->get($config->manageToolName) !== null) {
            throw new \InvalidArgumentException('A tool already uses the background task management name ' . $config->manageToolName . '.');
        }
        foreach ($registry->all() as $tool) {
            $this->validate($tool->spec(), $tool);
        }
        $registry->add(new FunctionTool(
            $config->manageToolName,
            'List, get, or cancel background tasks. Task results are delivered automatically.',
            [
                'type' => 'object',
                'properties' => [
                    'mode' => ['type' => 'string', 'enum' => ['list', 'get', 'cancel']],
                    'task_id' => ['type' => 'string'],
                ],
                'required' => ['mode'],
            ],
            $this->manage(...),
        ));
        $agent->addMiddleware(MiddlewareStages::invokeModel()->input(), $this->withBackgroundOptions(...));
        $agent->addHook(BeforeModelCallEvent::class, $this->beforeModel(...));
        $agent->addHook(AfterInvocationEvent::class, $this->afterInvocation(...));
        $this->restore();
    }

    public function restore(): void
    {
        $raw = SessionCodec::decode($this->agent->appState->get(self::STATE_KEY, []));
        $tasks = [];
        foreach (is_array($raw) ? $raw : [] as $task) {
            if (is_array($task)) {
                $tasks[] = BackgroundTask::fromArray($task);
            }
        }
        $this->delivering = [];
        $this->manager->restore($tasks);
    }

    public function route(ToolUseBlock $use, ?Tool $requested, ?Tool $selected): TaskRouting
    {
        $input = $use->input;
        $flag = false;
        if (is_array($input) && array_key_exists(self::FLAG, $input)) {
            $flag = $input[self::FLAG];
            unset($input[self::FLAG]);
            $use = new ToolUseBlock($use->name, $use->toolUseId, $input, $use->reasoningSignature);
            if (!is_bool($flag)) {
                return new TaskRouting($use, error: self::FLAG . ' must be a boolean.');
            }
        }
        if ($selected === null) {
            return new TaskRouting($use);
        }
        $mode = $this->config->mode($selected->name());
        if ($mode === null || $mode === 'never') {
            return new TaskRouting($use);
        }
        if (!$this->allowed($selected)) {
            return new TaskRouting($use, error: $this->config->explicitlyConfigured($selected->name())
                ? 'This tool cannot run in the background.' : null);
        }
        $requestedMode = $requested === null ? null : $this->config->mode($requested->name());

        return new TaskRouting($use, $mode === 'always' || ($flag && $requestedMode === 'agentic'));
    }

    public function allowed(?Tool $tool): bool
    {
        return $tool !== null && $this->config->mode($tool->name()) !== null && $this->config->mode($tool->name()) !== 'never'
            && $tool->name() !== $this->config->manageToolName && !in_array($tool->name(), self::UNSUPPORTED, true)
            && $this->agent->contextManager()?->isDeferredToolLoader($tool) !== true
            && !$tool instanceof StructuredOutputTool && !($tool instanceof AgentTool && $tool->delegate);
    }

    /** @param callable(TaskExecution): ToolResultBlock $execute */
    public function submit(ToolUseBlock $use, StateStore $state, callable $execute, ?InvocationContext $context): ToolResultBlock
    {
        $task = $this->manager->submit($use, $state, $execute, $context);
        delay(0);

        return new ToolResultBlock($use->toolUseId, 'success', [new TextBlock(implode("\n", [
            'Background task dispatched.', '', 'Task ID: ' . $task->id, 'Tool: ' . $task->toolName,
            'Status: ' . $task->status->value, '', 'Continue working. The result will be delivered when the task settles.',
        ]))]);
    }

    /**
     * @param array<string, mixed> $input
     * @return list<ContentBlock>
     */
    private function manage(array $input): array
    {
        $mode = $input['mode'] ?? null;
        if ($mode === 'list') {
            return [new JsonBlock(['tasks' => array_map(static fn (BackgroundTask $task): array => [
                'task_id' => $task->id, 'tool_name' => $task->toolName, 'status' => $task->status->value,
            ], $this->manager->list())])];
        }
        $id = $input['task_id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new \InvalidArgumentException('Provide task_id to inspect or cancel a background task.');
        }
        if ($mode === 'cancel') {
            $task = $this->manager->cancel($id);
            return [new JsonBlock(['task_id' => $task->id, 'status' => $task->status->value])];
        }

        return self::resultContent($this->manager->get($id));
    }

    private function withBackgroundOptions(mixed $value): InvokeModelContext
    {
        if (!$value instanceof InvokeModelContext) {
            throw new \TypeError('Background task selection requires an InvokeModelContext.');
        }
        $specs = [];
        foreach ($value->toolSpecs as $spec) {
            $tool = $this->agent->toolRegistry()->get($spec->name);
            $schema = $this->validate($spec, $tool);
            if (
                $spec->name !== StructuredOutputTool::NAME && $this->config->mode($spec->name) === 'agentic' &&
                $schema !== null && ($tool === null || $this->allowed($tool))
            ) {
                $schema['type'] = 'object';
                $schema['properties'] = [
                    ...($schema['properties'] ?? []),
                    self::FLAG => ['type' => 'boolean', 'description' => 'Run this tool in the background.'],
                ];
                $spec = new ToolSpec($spec->name, $spec->description, $schema, $spec->outputSchema, $spec->annotations);
            }
            $specs[] = $spec;
        }

        return $value->withToolSpecs($specs);
    }

    /** @return array<string, mixed>|null */
    private function validate(ToolSpec $spec, ?Tool $tool): ?array
    {
        $schema = $spec->inputSchema['json'] ?? $spec->inputSchema;
        $schema = is_array($schema) ? $schema : [];
        $properties = $schema['properties'] ?? null;
        $required = $schema['required'] ?? [];
        if ((is_array($properties) && array_key_exists(self::FLAG, $properties)) || (is_array($required) && in_array(self::FLAG, $required, true))) {
            throw new \InvalidArgumentException(sprintf('Tool "%s" declares the reserved parameter %s.', $spec->name, self::FLAG));
        }
        $simple = in_array($schema['type'] ?? null, [null, 'object'], true) && ($properties === null || is_array($properties))
            && array_intersect(array_keys($schema), self::COMPOSITE_SCHEMA_KEYS) === [];
        $mode = $this->config->mode($spec->name);
        if ($this->config->explicitlyConfigured($spec->name) && $mode !== 'never' && (($tool !== null && !$this->allowed($tool)) || (!$simple && $mode === 'agentic'))) {
            throw new \InvalidArgumentException(sprintf('Tool "%s" cannot use the configured background execution mode.', $spec->name));
        }

        return $simple ? $schema : null;
    }

    private function beforeModel(object $event): void
    {
        if (!$event instanceof BeforeModelCallEvent) {
            return;
        }
        $responses = [];
        foreach ($this->agent->interrupts() as $interrupt) {
            if ($interrupt->response !== null) {
                $responses[$interrupt->id] = $interrupt->response;
            }
        }
        foreach ($this->manager->list() as $task) {
            if ($task->status === TaskStatus::InputRequired) {
                $answers = array_intersect_key($responses, array_column($task->interrupts, null, 'id'));
                if ($answers !== []) {
                    $this->manager->resume($task->id, $answers);
                }
            }
        }
        if ($this->manager->hasLiveTasks()) {
            delay(0);
        }
        $tasks = $this->manager->list();
        $interrupts = [];
        foreach ($tasks as $task) {
            if ($task->status === TaskStatus::InputRequired) {
                $interrupts = [...$interrupts, ...$task->interrupts];
            }
        }
        if ($interrupts !== []) {
            throw new InterruptException($interrupts[0], array_slice($interrupts, 1));
        }
        $this->deliver($event, $tasks);
    }

    private function afterInvocation(object $event): void
    {
        if (!$event instanceof AfterInvocationEvent || $event->result === null || $event->result->stopReason === StopReason::Interrupt) {
            return;
        }
        $signal = $this->agent->currentCancellationSignal();
        $bridge = $signal === null ? null : new CancellationBridge($signal);
        try {
            $tasks = $this->manager->list();
            $requiresInput = static fn (BackgroundTask $task): bool => $task->status === TaskStatus::InputRequired;
            while (
                $this->config->waitForCompletion && !$this->agent->isCancelled()
                && !array_any($tasks, $requiresInput)
                && !array_all($tasks, static fn (BackgroundTask $task): bool => $task->status->isTerminal())
            ) {
                $this->manager->waitForNextSettlement($bridge?->cancellation());
                $tasks = $this->manager->list();
            }
            if ($this->agent->isCancelled()) {
                return;
            }
            if (array_any($tasks, $requiresInput)) {
                $event->resume ??= [];
            } else {
                $this->deliver($event, $tasks);
            }
        } catch (CancelledException $error) {
            if (!$this->agent->isCancelled()) {
                throw $error;
            }
        } finally {
            $bridge?->close();
        }
    }

    /** @param list<BackgroundTask> $tasks */
    private function deliver(ContinuationHost $event, array $tasks): void
    {
        $messages = [];
        $ids = [];
        foreach ($tasks as $task) {
            if (!$task->status->isTerminal() || isset($this->delivering[$task->id])) {
                continue;
            }
            $ids[] = $task->id;
            $this->delivering[$task->id] = true;
            $messages[] = new Message(Role::Assistant, [new ToolUseBlock(
                $this->config->manageToolName,
                $task->id,
                ['mode' => 'get', 'task_id' => $task->id],
            )]);
            $messages[] = new Message(Role::User, [new ToolResultBlock($task->id, 'success', self::resultContent($task))]);
        }
        if ($ids === []) {
            return;
        }
        $release = function () use ($ids): void {
            foreach ($ids as $id) {
                unset($this->delivering[$id]);
            }
        };
        $event->addContinuation(new ContinuationInput($messages, function () use ($release, $ids): void {
            $release();
            $this->manager->remove($ids);
        }, $release));
    }

    /** @return non-empty-list<ContentBlock> */
    private static function resultContent(BackgroundTask $task): array
    {
        $metadata = $task->jsonSerialize();
        unset($metadata['result']);

        return [new JsonBlock($metadata), ...($task->content ?? [])];
    }

    private function persist(): void
    {
        $tasks = $this->manager->list();
        if ($tasks === []) {
            $this->agent->appState->delete(self::STATE_KEY);
        } else {
            $this->agent->appState->set(self::STATE_KEY, SessionCodec::encode(array_map(
                static fn (BackgroundTask $task): array => $task->jsonSerialize(),
                $tasks,
            )));
        }
    }
}
