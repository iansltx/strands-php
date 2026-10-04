<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Agent\Agent;
use Strands\Agent\Snapshot;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\HookProvider;
use Strands\Hooks\HookRegistry;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;

/**
 * Iterative-refinement plugin.
 *
 * Validates the agent's response after each invocation; if it does not satisfy the goal, feeds
 * validator feedback back as a user message and re-enters the agent loop through
 * {@see AfterInvocationEvent::$resume}. Loops until validation passes, `maxAttempts` is reached,
 * or `timeout` elapses.
 *
 * A single GoalLoop instance can be attached to multiple Agents; per-agent run state lives in a
 * \WeakMap keyed by the agent, so concurrent runs on different agents do not interfere and agents
 * remain collectable once the caller drops them. Only one GoalLoop is supported per agent.
 *
 * The natural-language goal form judges the working transcript with an internal agent built from
 * the host's model (see {@see GoalJudge}); that judge is constructed without plugins, so
 * validation can never recurse. The programmatic form takes a validator callable
 * `callable(Message $response, Agent $agent): bool|array{passed: bool, feedback: string}`.
 *
 * Example:
 * ```php
 * $concise = new GoalLoop(
 *     goal: 'At most 3 sentences, accessible to a 10-year-old, no jargon.',
 *     maxAttempts: 3,
 * );
 * $agent = new Agent(new AgentConfig(model: $model, plugins: [$concise]));
 * $agent->invoke('Explain how rainbows form.');
 * ```
 */
final class GoalLoop implements Plugin, RuntimePlugin, HookProvider
{
    /** Default plugin name. */
    public const DEFAULT_NAME = 'strands:goal-loop';

    /**
     * Agents that already carry a GoalLoop; mirrors the upstream module-level WeakSet that stops
     * two loops on one agent from both writing the resume field.
     *
     * @var \WeakMap<Agent, bool>|null
     */
    private static ?\WeakMap $agentsWithGoalLoop = null;

    private readonly string $pluginName;

    private readonly ?string $goal;

    /** @var \Closure(Message, Agent): (bool|array{passed?: bool, feedback?: string})|null */
    private readonly ?\Closure $validator;

    private readonly GoalJudgeConfig $judgeConfig;

    private readonly int|float $maxAttempts;

    private readonly float $timeout;

    private readonly bool $preserveContext;

    /** @var \Closure(?string): (string|ContentBlock|list<ContentBlock>) */
    private readonly \Closure $resumePromptTemplate;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /** @var \WeakMap<Agent, GoalRunState> */
    private \WeakMap $runs;

    /**
     * Args: goal — what "done" means for this loop, either a natural-language string judged by an
     * internal agent or a programmatic validator callable; judge — tuning for the auto-built
     * natural-language judge, ignored when goal is a callable; maxAttempts — maximum number of
     * attempts before stopping, INF for unbounded; timeout — wall-clock budget in seconds for the
     * whole run, INF for unbounded; name — plugin name, must be unique per agent;
     * preserveContext — whether to keep conversation history across retries; when false, each
     * failed attempt restores the agent's session state to what it was immediately before the
     * first model call; resumePromptTemplate — builds the user message fed before each retry and
     * receives the trimmed validator feedback (or null); clock — monotonic time source in seconds.
     *
     * @param string|callable(Message, Agent): (bool|array{passed?: bool, feedback?: string}) $goal
     * @param int|float $maxAttempts
     * @param (callable(?string): (string|ContentBlock|list<ContentBlock>))|null $resumePromptTemplate
     * @param (callable(): (float|int))|null $clock
     */
    public function __construct(
        string|callable $goal,
        ?GoalJudgeConfig $judge = null,
        int|float $maxAttempts = INF,
        float $timeout = INF,
        string $name = self::DEFAULT_NAME,
        bool $preserveContext = true,
        ?callable $resumePromptTemplate = null,
        ?callable $clock = null,
    ) {
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException(
                sprintf('max_attempts=<%s> | must be at least 1', self::number($maxAttempts)),
            );
        }

        if ($timeout <= 0) {
            throw new \InvalidArgumentException(
                sprintf('timeout=<%s> | must be positive', self::number($timeout)),
            );
        }

        $this->pluginName = $name;
        $this->goal = is_string($goal) ? $goal : null;
        $this->validator = is_string($goal) ? null : \Closure::fromCallable($goal);
        $this->judgeConfig = $judge ?? new GoalJudgeConfig();
        $this->maxAttempts = $maxAttempts;
        $this->timeout = $timeout;
        $this->preserveContext = $preserveContext;
        $this->resumePromptTemplate = $resumePromptTemplate !== null
            ? \Closure::fromCallable($resumePromptTemplate)
            : \Closure::fromCallable(self::defaultResumePrompt(...));
        // Monotonic by default: a wall-clock adjustment must not extend or collapse a run's budget.
        $this->clock = \Closure::fromCallable(
            $clock ?? static fn(): float => hrtime(true) / 1_000_000_000,
        );
        $this->runs = new \WeakMap();

        if (is_infinite((float) $maxAttempts) && is_infinite($timeout)) {
            trigger_error(
                sprintf('%s has no max_attempts or timeout; execution is unbounded', $name),
                \E_USER_WARNING,
            );
        }
    }

    public function name(): string
    {
        return $this->pluginName;
    }

    public function decorateModel(Model $model): Model
    {
        return $model;
    }

    /**
     * Result of the most recent completed run on the agent.
     *
     * Returns null when no run has finished on that agent since this plugin was constructed, or
     * when a run is still in flight.
     */
    public function lastResult(Agent $agent): ?GoalResult
    {
        $run = $this->runs[$agent] ?? null;

        return $run instanceof GoalRunState ? $run->result : null;
    }

    /** Register hooks on the agent. Called by the plugin registry. */
    public function initialize(Agent $agent): void
    {
        $attached = self::agentsWithGoalLoop();
        if ($attached[$agent] ?? false) {
            throw new \RuntimeException(
                sprintf(
                    '%s: another GoalLoop is already attached to this agent; '
                    . 'only one GoalLoop is supported per agent',
                    $this->pluginName,
                ),
            );
        }

        $attached[$agent] = true;
        $agent->addHookProvider($this);
    }

    /** Register the plugin's hooks on an agent hook registry. */
    public function registerHooks(HookRegistry $registry): void
    {
        $registry->add(
            BeforeInvocationEvent::class,
            function (object $event): void {
                if (!$event instanceof BeforeInvocationEvent) {
                    return;
                }

                $existing = $this->runs[$event->agent] ?? null;
                if ($existing instanceof GoalRunState && $existing->resumed) {
                    $existing->resumed = false;

                    return;
                }

                $this->runs[$event->agent] = new GoalRunState($this->now());
            },
        );

        if (!$this->preserveContext) {
            $registry->add(
                BeforeModelCallEvent::class,
                function (object $event): void {
                    if (!$event instanceof BeforeModelCallEvent) {
                        return;
                    }

                    $run = $this->runs[$event->agent] ?? null;
                    // Upstream's "session" preset includes conversation_manager_state (no TS
                    // equivalent) but lacks system_prompt; system_prompt is added explicitly here
                    // to match the upstream snapshot parity.
                    if ($run instanceof GoalRunState && $run->initialSnapshot === null) {
                        $run->initialSnapshot = $event->agent->takeSnapshot()->select(
                            Snapshot::PRESET_SESSION,
                            [Snapshot::FIELD_SYSTEM_PROMPT],
                            [Snapshot::FIELD_STATE],
                        );
                    }
                },
            );
        }

        $registry->add(
            AfterInvocationEvent::class,
            function (object $event): void {
                if ($event instanceof AfterInvocationEvent) {
                    $this->afterInvocation($event);
                }
            },
        );
    }

    /** Validate the response produced by the invocation and, on failure, re-enter the loop. */
    private function afterInvocation(AfterInvocationEvent $event): void
    {
        $run = $this->runs[$event->agent] ?? null;
        if (!$run instanceof GoalRunState) {
            return;
        }

        if ($this->now() - $run->startTime >= $this->timeout) {
            $this->finishRun($run, GoalStopReason::Timeout);

            return;
        }

        $response = GoalJudge::lastAssistantMessage($event->agent->messages());
        if (!$response instanceof Message) {
            return;
        }

        $attemptNumber = count($run->attempts) + 1;

        try {
            $outcome = $this->validate($response, $event->agent);
        } catch (\Throwable $exception) {
            $outcome = new ValidationOutcome(false, 'Validator error: ' . $exception->getMessage());
        }

        $run->attempts[] = new GoalAttempt(
            $attemptNumber,
            $outcome->passed,
            $outcome->feedback,
        );

        if ($outcome->passed) {
            $this->finishRun($run, GoalStopReason::Satisfied);

            return;
        }

        if ($attemptNumber >= $this->maxAttempts) {
            $this->finishRun($run, GoalStopReason::MaxAttempts);

            return;
        }

        if ($run->initialSnapshot instanceof Snapshot) {
            $event->agent->loadSnapshot($run->initialSnapshot);
        }

        $feedback = $outcome->feedback;
        $event->resume = ($this->resumePromptTemplate)(
            $feedback !== null && trim($feedback) !== '' ? trim($feedback) : null,
        );
        $run->resumed = true;
    }

    private function validate(Message $response, Agent $agent): ValidationOutcome
    {
        if ($this->goal !== null) {
            return GoalJudge::judge(
                $this->goal,
                $agent,
                $this->judgeConfig->model,
                $this->judgeConfig->systemPrompt,
            );
        }

        $validator = $this->validator;
        if (!$validator instanceof \Closure) {
            return new ValidationOutcome(false);
        }

        return self::normalizeValidatorReturn($validator($response, $agent));
    }

    /**
     * Coerce the validator return shapes into a canonical outcome.
     *
     * Booleans are shorthand: true passes, false fails with no feedback. The array form
     * `{"passed": bool, "feedback": str}` carries actionable feedback for the next attempt.
     */
    private static function normalizeValidatorReturn(mixed $result): ValidationOutcome
    {
        if (is_bool($result)) {
            return new ValidationOutcome($result);
        }

        if (!is_array($result)) {
            return new ValidationOutcome(false);
        }

        $feedback = $result['feedback'] ?? null;

        return new ValidationOutcome(
            (bool) ($result['passed'] ?? false),
            is_string($feedback) ? $feedback : null,
        );
    }

    private function finishRun(GoalRunState $run, GoalStopReason $stopReason): void
    {
        $run->result = new GoalResult(
            $stopReason === GoalStopReason::Satisfied,
            $stopReason,
            $run->attempts,
        );
        $run->resumed = false;
    }

    /** Default template for the user message fed to the agent before each retry. */
    private static function defaultResumePrompt(?string $feedback): string
    {
        if ($feedback === null || $feedback === '') {
            return 'Your previous attempt did not satisfy the goal. Produce a new, corrected '
                . 'response that fully satisfies it — do not restate or lightly edit the previous attempt.';
        }

        return "Your previous attempt did not satisfy the goal.\n\n"
            . "Feedback on what was wrong:\n{$feedback}\n\n"
            . 'Address every point above and produce a new, corrected response that fully satisfies '
            . 'the goal. Do not restate or lightly edit the previous attempt — fix the specific problems '
            . 'called out.';
    }

    private function now(): float
    {
        return ($this->clock)();
    }

    private static function number(int|float $value): string
    {
        return is_float($value) && is_finite($value) && floor($value) === $value
            ? (string) (int) $value
            : (string) $value;
    }

    /** @return \WeakMap<Agent, bool> */
    private static function agentsWithGoalLoop(): \WeakMap
    {
        return self::$agentsWithGoalLoop ??= new \WeakMap();
    }
}
