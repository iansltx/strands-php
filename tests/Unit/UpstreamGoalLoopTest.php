<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\StructuredOutputSchema;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\JudgeScriptedModel;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\VendedPlugins\GoalAttempt;
use Strands\VendedPlugins\GoalJudge;
use Strands\VendedPlugins\GoalJudgeConfig;
use Strands\VendedPlugins\GoalJudgeOutcome;
use Strands\VendedPlugins\GoalLoop;
use Strands\VendedPlugins\GoalResult;
use Strands\VendedPlugins\GoalStopReason;

final class UpstreamGoalLoopTest extends TestCase
{
    private const FEEDBACK_PROMPT_PREFIX = "Your previous attempt did not satisfy the goal.\n\n"
        . "Feedback on what was wrong:\n";

    private const FEEDBACK_PROMPT_SUFFIX = "\n\nAddress every point above and produce a new, corrected "
        . 'response that fully satisfies the goal. Do not restate or lightly edit the previous attempt '
        . '— fix the specific problems called out.';

    private const NO_FEEDBACK_PROMPT =
        'Your previous attempt did not satisfy the goal. Produce a new, corrected response that fully '
        . 'satisfies it — do not restate or lightly edit the previous attempt.';

    // ---- construction ---------------------------------------------------------------

    public function testGoalLoopDefaultsMatchUpstream(): void
    {
        $loop = new GoalLoop(goal: 'Be brief.', maxAttempts: 2);
        $agent = new Agent(new AgentConfig(model: new ScriptedModel([])));

        self::assertSame('strands:goal-loop', $loop->name());
        self::assertNull($loop->lastResult($agent));
        $model = new ScriptedModel([]);
        self::assertSame($model, $loop->decorateModel($model));
    }

    public function testGoalLoopRejectsNonPositiveAttempts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_attempts=<0> | must be at least 1');
        new GoalLoop(goal: 'Be brief.', maxAttempts: 0);
    }

    public function testGoalLoopRejectsFractionalAttemptsBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_attempts=<0.5> | must be at least 1');
        new GoalLoop(goal: 'Be brief.', maxAttempts: 0.5);
    }

    public function testGoalLoopRejectsNonPositiveTimeout(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('timeout=<0> | must be positive');
        new GoalLoop(goal: 'Be brief.', maxAttempts: 2, timeout: 0.0);
    }

    public function testGoalLoopWarnsWhenBothBoundsAreInfinite(): void
    {
        $warnings = [];
        set_error_handler(
            static function (int $severity, string $message) use (&$warnings): bool {
                $warnings[] = $message;

                return true;
            },
            \E_USER_WARNING,
        );

        try {
            new GoalLoop(goal: 'Be brief.');
        } finally {
            restore_error_handler();
        }

        self::assertSame(
            ['strands:goal-loop has no max_attempts or timeout; execution is unbounded'],
            $warnings,
        );
    }

    public function testGoalLoopRejectsASecondInstanceOnTheSameAgent(): void
    {
        $first = new GoalLoop(goal: 'Be brief.', maxAttempts: 2);
        new Agent(new AgentConfig(
            model: new ScriptedModel([]),
            plugins: [$first],
        ));

        // A second loop needs a distinct plugin name to get past the registry's own duplicate check.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'strands:second-goal-loop: another GoalLoop is already attached to this agent; '
            . 'only one GoalLoop is supported per agent',
        );
        new Agent(new AgentConfig(
            model: new ScriptedModel([]),
            plugins: [$first, new GoalLoop(goal: 'Be brief.', maxAttempts: 2, name: 'strands:second-goal-loop')],
        ));
    }

    // ---- natural-language judge ------------------------------------------------------

    public function testJudgePassesOnTheFirstAttempt(): void
    {
        $judgeModel = new JudgeScriptedModel([['passed' => true]]);
        $loop = new GoalLoop(
            goal: 'Be brief.',
            judge: new GoalJudgeConfig(model: $judgeModel),
            maxAttempts: 3,
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('short and clear')]),
            plugins: [$loop],
        ));

        $result = $agent->invoke('say hi');

        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame('short and clear', $result->text());

        $last = $loop->lastResult($agent);
        self::assertInstanceOf(GoalResult::class, $last);
        self::assertTrue($last->passed);
        self::assertSame(GoalStopReason::Satisfied, $last->stopReason);
        self::assertCount(1, $last->attempts);
        self::assertSame(1, $last->attempts[0]->attempt);
        self::assertTrue($last->attempts[0]->passed);
        self::assertNull($last->attempts[0]->feedback);

        // The judge runs on the host's model and receives the upstream prompt verbatim.
        self::assertSame(1, $judgeModel->calls);
        self::assertSame(GoalJudge::SYSTEM_PROMPT, $judgeModel->systemPrompts[0]);
        $prompt = $judgeModel->prompts[0];
        self::assertStringStartsWith("Goal:\nBe brief.\n\nConversation transcript:\n", $prompt);
        self::assertStringContainsString('[user]', $prompt);
        self::assertStringContainsString('say hi', $prompt);
        self::assertStringContainsString('[assistant]', $prompt);
        self::assertStringContainsString('short and clear', $prompt);
    }

    public function testJudgeRetriesWithFeedbackUntilItPasses(): void
    {
        $judgeModel = new JudgeScriptedModel([
            ['passed' => false, 'feedback' => '  Too wordy.  '],
            ['passed' => false, 'feedback' => 'Still too wordy.'],
            ['passed' => true],
        ]);
        $loop = new GoalLoop(
            goal: 'Be brief.',
            judge: new GoalJudgeConfig(model: $judgeModel),
            maxAttempts: 5,
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::text('first attempt'),
                Events::text('second attempt'),
                Events::text('third attempt'),
            ]),
            plugins: [$loop],
        ));

        $result = $agent->invoke('say hi');

        self::assertSame('third attempt', $result->text());
        self::assertSame(3, $judgeModel->calls);

        $last = $loop->lastResult($agent);
        self::assertInstanceOf(GoalResult::class, $last);
        self::assertTrue($last->passed);
        self::assertSame(GoalStopReason::Satisfied, $last->stopReason);
        self::assertCount(3, $last->attempts);
        self::assertSame([1, 2, 3], array_map(
            static fn(GoalAttempt $attempt): int => $attempt->attempt,
            $last->attempts,
        ));
        // Feedback is recorded verbatim; only the resume prompt trims it.
        self::assertSame('  Too wordy.  ', $last->attempts[0]->feedback);
        self::assertSame('Still too wordy.', $last->attempts[1]->feedback);
        self::assertNull($last->attempts[2]->feedback);

        $retries = $this->userTexts($agent);
        self::assertSame('say hi', $retries[0]);
        self::assertSame(
            self::FEEDBACK_PROMPT_PREFIX . 'Too wordy.' . self::FEEDBACK_PROMPT_SUFFIX,
            $retries[1],
        );
        self::assertSame(
            self::FEEDBACK_PROMPT_PREFIX . 'Still too wordy.' . self::FEEDBACK_PROMPT_SUFFIX,
            $retries[2],
        );

        // Context is preserved by default: each retry sees the failed attempt and its feedback.
        self::assertStringContainsString('first attempt', $judgeModel->prompts[1]);
        self::assertStringContainsString('Too wordy.', $judgeModel->prompts[1]);
        self::assertStringContainsString('second attempt', $judgeModel->prompts[2]);
    }

    public function testGoalLoopStopsAfterMaxAttempts(): void
    {
        $judgeModel = new JudgeScriptedModel([
            ['passed' => false, 'feedback' => 'nope'],
            ['passed' => false, 'feedback' => 'still nope'],
            ['passed' => false, 'feedback' => 'never'],
        ]);
        $loop = new GoalLoop(
            goal: 'Be brief.',
            judge: new GoalJudgeConfig(model: $judgeModel),
            maxAttempts: 3,
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::text('one'),
                Events::text('two'),
                Events::text('three'),
            ]),
            plugins: [$loop],
        ));

        $result = $agent->invoke('say hi');

        self::assertSame('three', $result->text());
        self::assertSame(3, $judgeModel->calls);

        $last = $loop->lastResult($agent);
        self::assertInstanceOf(GoalResult::class, $last);
        self::assertFalse($last->passed);
        self::assertSame(GoalStopReason::MaxAttempts, $last->stopReason);
        self::assertCount(3, $last->attempts);
        self::assertSame('never', $last->attempts[2]->feedback);
        self::assertFalse($last->attempts[2]->passed);
        // One user turn plus two retry prompts: the cap is hit before a third retry is appended.
        self::assertCount(3, $this->userTexts($agent));
    }

    public function testGoalLoopStopsOnTimeoutWithAControlledClock(): void
    {
        // start_time reads 100.0, the after-invocation budget check reads 200.0 (>= the 50s budget).
        $times = [100.0, 200.0];
        $judgeModel = new JudgeScriptedModel([['passed' => false, 'feedback' => 'first miss']]);
        $loop = new GoalLoop(
            goal: 'Be brief.',
            judge: new GoalJudgeConfig(model: $judgeModel),
            maxAttempts: 5,
            timeout: 50.0,
            clock: static function () use (&$times): float {
                return array_shift($times) ?? 300.0;
            },
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('one'), Events::text('two')]),
            plugins: [$loop],
        ));

        $result = $agent->invoke('say hi');

        self::assertSame('one', $result->text());
        self::assertSame(0, $judgeModel->calls);
        $last = $loop->lastResult($agent);
        self::assertInstanceOf(GoalResult::class, $last);
        self::assertFalse($last->passed);
        self::assertSame(GoalStopReason::Timeout, $last->stopReason);
        // The timeout fires before the response is validated, so the run has no attempts.
        self::assertSame([], $last->attempts);
    }

    public function testGoalLoopTimesOutAfterAnAttempt(): void
    {
        // The budget is spent while the model retries: attempt 1 fails, then the clock jumps.
        $times = [0.0, 1.0, 1000.0];
        $judgeModel = new JudgeScriptedModel([['passed' => false, 'feedback' => 'first miss']]);
        $loop = new GoalLoop(
            goal: 'Be brief.',
            judge: new GoalJudgeConfig(model: $judgeModel),
            maxAttempts: 5,
            timeout: 60.0,
            clock: static function () use (&$times): float {
                return array_shift($times) ?? 2000.0;
            },
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('one'), Events::text('two')]),
            plugins: [$loop],
        ));

        $agent->invoke('say hi');

        $last = $loop->lastResult($agent);
        self::assertInstanceOf(GoalResult::class, $last);
        self::assertFalse($last->passed);
        self::assertSame(GoalStopReason::Timeout, $last->stopReason);
        self::assertCount(1, $last->attempts);
        self::assertSame('first miss', $last->attempts[0]->feedback);
        self::assertCount(2, $this->userTexts($agent));
    }

    public function testJudgeRecoversFromProseOnItsOwnRetry(): void
    {
        // Prose first, a verdict second: the judge agent's own structured-output retry recovers,
        // so the goal loop records a single satisfied attempt.
        $judgeModel = new JudgeScriptedModel([null, ['passed' => true]]);
        $loop = new GoalLoop(
            goal: 'Be brief.',
            judge: new GoalJudgeConfig(model: $judgeModel),
            maxAttempts: 2,
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('prose only')]),
            plugins: [$loop],
        ));

        $agent->invoke('say hi');

        self::assertSame(2, $judgeModel->calls);
        $last = $loop->lastResult($agent);
        self::assertInstanceOf(GoalResult::class, $last);
        self::assertCount(1, $last->attempts);
        self::assertTrue($last->passed);
        self::assertSame(GoalStopReason::Satisfied, $last->stopReason);
    }

    public function testJudgeWithNoStructuredOutcomeFailsTheAttempt(): void
    {
        // A judge that keeps emitting a malformed verdict never yields structured output, so the
        // loop treats the run as failed with the upstream message.
        $judgeModel = new JudgeScriptedModel([['passed' => 'yes']]);
        $loop = new GoalLoop(
            goal: 'Be brief.',
            judge: new GoalJudgeConfig(model: $judgeModel),
            maxAttempts: 1,
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('answer')]),
            plugins: [$loop],
        ));

        $agent->invoke('say hi');

        $last = $loop->lastResult($agent);
        self::assertInstanceOf(GoalResult::class, $last);
        self::assertFalse($last->passed);
        self::assertSame(GoalStopReason::MaxAttempts, $last->stopReason);
        self::assertCount(1, $last->attempts);
        self::assertSame('Judge produced no structured outcome.', $last->attempts[0]->feedback);
    }

    public function testJudgeModelIsNeverGivenTheGoalLoopPlugin(): void
    {
        $judgeModel = new JudgeScriptedModel([['passed' => true]]);
        $loop = new GoalLoop(
            goal: 'Be brief.',
            judge: new GoalJudgeConfig(model: $judgeModel),
            maxAttempts: 2,
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('ok')]),
            plugins: [$loop],
        ));

        $agent->invoke('say hi');

        // Exactly one verdict: the judge agent's own loop never re-entered validation.
        self::assertSame(1, $judgeModel->calls);
        self::assertTrue($loop->lastResult($agent)?->passed);
    }

    public function testJudgeFallsBackToTheHostModelWhenNoneIsConfigured(): void
    {
        // The host model doubles as judge: turn one is the answer, turn two is the verdict.
        $hostModel = new ScriptedModel([
            Events::text('short and clear'),
            Events::toolUse('structured_output', 'judge-1', '{"passed":true}'),
        ]);
        $loop = new GoalLoop(goal: 'Be brief.', maxAttempts: 2);
        $agent = new Agent(new AgentConfig(
            model: $hostModel,
            plugins: [$loop],
        ));

        $agent->invoke('say hi');

        self::assertSame(2, $hostModel->calls);
        self::assertTrue($loop->lastResult($agent)?->passed);
    }

    // ---- programmatic validator ------------------------------------------------------

    public function testValidatorCallableBooleanPass(): void
    {
        $seen = [];
        $loop = new GoalLoop(
            goal: function (Message $response, Agent $host) use (&$seen): bool {
                $seen[] = [$response->text(), $host];

                return true;
            },
            maxAttempts: 3,
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('fine')]),
            plugins: [$loop],
        ));

        $agent->invoke('say hi');

        self::assertCount(1, $seen);
        self::assertSame('fine', $seen[0][0]);
        self::assertSame($agent, $seen[0][1]);

        $last = $loop->lastResult($agent);
        self::assertInstanceOf(GoalResult::class, $last);
        self::assertTrue($last->passed);
        self::assertSame(GoalStopReason::Satisfied, $last->stopReason);
    }

    public function testValidatorCallableArrayFormCarriesFeedback(): void
    {
        $calls = 0;
        $loop = new GoalLoop(
            goal: function () use (&$calls): array {
                $calls++;

                return $calls === 1
                    ? ['passed' => false, 'feedback' => 'Cap it at 50.']
                    : ['passed' => true];
            },
            maxAttempts: 4,
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('draft'), Events::text('final')]),
            plugins: [$loop],
        ));

        $agent->invoke('say hi');

        self::assertSame(2, $calls);
        $last = $loop->lastResult($agent);
        self::assertInstanceOf(GoalResult::class, $last);
        self::assertTrue($last->passed);
        self::assertCount(2, $last->attempts);
        self::assertFalse($last->attempts[0]->passed);
        self::assertSame('Cap it at 50.', $last->attempts[0]->feedback);
        self::assertSame(
            self::FEEDBACK_PROMPT_PREFIX . 'Cap it at 50.' . self::FEEDBACK_PROMPT_SUFFIX,
            $this->userTexts($agent)[1],
        );
    }

    public function testValidatorExceptionBecomesAFailedAttempt(): void
    {
        $loop = new GoalLoop(
            goal: static function (): bool {
                throw new \RuntimeException('validator exploded');
            },
            maxAttempts: 2,
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('one'), Events::text('two')]),
            plugins: [$loop],
        ));

        $agent->invoke('say hi');

        $last = $loop->lastResult($agent);
        self::assertInstanceOf(GoalResult::class, $last);
        self::assertFalse($last->passed);
        self::assertSame(GoalStopReason::MaxAttempts, $last->stopReason);
        self::assertSame('Validator error: validator exploded', $last->attempts[0]->feedback);
        self::assertSame(
            self::FEEDBACK_PROMPT_PREFIX . 'Validator error: validator exploded' . self::FEEDBACK_PROMPT_SUFFIX,
            $this->userTexts($agent)[1],
        );
    }

    public function testCustomResumePromptTemplateIsUsed(): void
    {
        $loop = new GoalLoop(
            goal: static fn(): array => ['passed' => false, 'feedback' => ' redo '],
            maxAttempts: 2,
            resumePromptTemplate: static fn(?string $feedback): string => sprintf(
                'Retry (%s).',
                $feedback ?? 'no feedback',
            ),
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('one'), Events::text('two')]),
            plugins: [$loop],
        ));

        $agent->invoke('say hi');

        self::assertSame('Retry (redo).', $this->userTexts($agent)[1]);
        self::assertFalse($loop->lastResult($agent)?->passed);
    }

    // ---- context preservation --------------------------------------------------------

    public function testPreserveContextFalseRestoresThePreAttemptSnapshot(): void
    {
        $loop = new GoalLoop(
            goal: static fn(Message $response): bool => strlen($response->text()) <= 10,
            maxAttempts: 3,
            preserveContext: false,
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::text('verbose rambling answer'),
                Events::text('brief'),
            ]),
            plugins: [$loop],
        ));

        $agent->invoke('say hi');

        self::assertTrue($loop->lastResult($agent)?->passed);
        // The failed attempt and its retry prompt were rolled back before the retry was appended,
        // so only the original user turn (now carrying the retry prompt) and the answer remain.
        self::assertSame(['user', 'assistant'], $this->roles($agent));
        self::assertStringContainsString('say hi', $agent->messages()[0]->text());
        self::assertStringContainsString(self::NO_FEEDBACK_PROMPT, $agent->messages()[0]->text());
        self::assertSame('brief', $agent->messages()[1]->text());
    }

    public function testPreserveContextTrueKeepsTheFailedAttemptInHistory(): void
    {
        $loop = new GoalLoop(
            goal: static fn(Message $response): bool => strlen($response->text()) <= 10,
            maxAttempts: 3,
        );
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::text('verbose rambling answer'),
                Events::text('brief'),
            ]),
            plugins: [$loop],
        ));

        $agent->invoke('say hi');

        self::assertSame(['user', 'assistant', 'user', 'assistant'], $this->roles($agent));
        self::assertSame('verbose rambling answer', $agent->messages()[1]->text());
        self::assertTrue($loop->lastResult($agent)?->passed);
    }

    // ---- multi-agent isolation -------------------------------------------------------

    public function testTwoAgentsSharingOnePluginStayIsolated(): void
    {
        $loop = new GoalLoop(
            goal: static fn(Message $response): bool => $response->text() === 'ok',
            maxAttempts: 2,
        );
        $agentA = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('ok')]),
            plugins: [$loop],
        ));
        $agentB = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('bad'), Events::text('ok')]),
            plugins: [$loop],
        ));

        $agentA->invoke('a');
        $agentB->invoke('b');

        $resultA = $loop->lastResult($agentA);
        $resultB = $loop->lastResult($agentB);
        self::assertInstanceOf(GoalResult::class, $resultA);
        self::assertInstanceOf(GoalResult::class, $resultB);
        self::assertSame(GoalStopReason::Satisfied, $resultA->stopReason);
        self::assertCount(1, $resultA->attempts);
        self::assertSame(GoalStopReason::Satisfied, $resultB->stopReason);
        self::assertCount(2, $resultB->attempts);

        // A second run on agent A resets only agent A's attempt counter.
        $second = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('ok')]),
            plugins: [$loop],
        ));
        $second->invoke('a again');

        $resultA = $loop->lastResult($agentA);
        self::assertInstanceOf(GoalResult::class, $resultA);
        self::assertCount(1, $resultA->attempts);
        self::assertCount(2, $resultB->attempts);
    }

    public function testALastResultIsAbsentBeforeAnyRunCompletes(): void
    {
        $loop = new GoalLoop(goal: static fn(): bool => true, maxAttempts: 1);
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([Events::text('one')]),
            plugins: [$loop],
        ));

        self::assertNull($loop->lastResult($agent));

        $agent->invoke('say hi');

        self::assertNotNull($loop->lastResult($agent));
        // Another agent on the same plugin instance has no run of its own.
        self::assertNull($loop->lastResult(new Agent(new AgentConfig(model: new ScriptedModel([])))));
    }

    // ---- judge primitives ------------------------------------------------------------

    public function testJudgePromptRendersToolCallsAndTruncatesLongText(): void
    {
        $long = str_repeat('x', 600);
        $transcript = [
            Message::user('start'),
            new Message(Role::Assistant, [
                new ToolUseBlock('lookup', 't1', ['key' => 'value']),
            ]),
            new Message(Role::User, [
                new ToolResultBlock('t1', 'success', [new TextBlock($long)]),
            ]),
        ];

        $prompt = GoalJudge::buildPrompt('Be brief.', $transcript);

        self::assertStringContainsString('[tool-call: lookup] input={"key":"value"}', $prompt);
        self::assertStringContainsString(
            '[tool-result: success] ' . str_repeat('x', 500) . '… [100 more chars]',
            $prompt,
        );
        self::assertSame('plain', GoalJudge::truncate('plain'));
        self::assertNull(GoalJudge::renderBlock(new JsonBlock(['a' => 1])));
        self::assertSame(
            ['{"a":1}'],
            GoalJudge::extractResultText([new JsonBlock(['a' => 1])]),
        );
    }

    public function testJudgeSystemPromptIsUpstreamVerbatim(): void
    {
        self::assertStringStartsWith("# Goal Evaluation\n\n## Overview\n", GoalJudge::SYSTEM_PROMPT);
        self::assertStringEndsWith(
            'You MUST respond only by calling the strands_structured_output tool, and You MUST NOT'
            . "\n  write any other text, because the caller parses the structured output and discards"
            . ' prose.',
            GoalJudge::SYSTEM_PROMPT,
        );
    }

    public function testJudgeOutcomeSchemaCarriesUpstreamFieldDescriptions(): void
    {
        $schema = StructuredOutputSchema::fromClass(GoalJudgeOutcome::class);

        self::assertSame('GoalJudgeOutcome', $schema->name);
        self::assertSame(
            'True if and only if the response fully satisfies every part of the stated goal.',
            $schema->schema['properties']['passed']['description'],
        );
        self::assertSame(['passed'], $schema->schema['required']);
        self::assertStringContainsString(
            'Quote or point at the offending part of the response',
            $schema->schema['properties']['feedback']['description'],
        );
        self::assertTrue(GoalJudgeOutcome::fromArray(['passed' => true])->passed);
        self::assertNull(GoalJudgeOutcome::fromArray(['passed' => false])->feedback);
    }

    public function testLastAssistantMessageFindsTheLatestAssistantTurn(): void
    {
        $transcript = [Message::user('a'), Message::assistant('b'), Message::user('c')];

        self::assertSame('b', GoalJudge::lastAssistantMessage($transcript)?->text());
        self::assertNull(GoalJudge::lastAssistantMessage([Message::user('a')]));
    }

    // ---- helpers ---------------------------------------------------------------------

    /** @return list<string> */
    private function userTexts(Agent $agent): array
    {
        $texts = [];
        foreach ($agent->messages() as $message) {
            if ($message->role === Role::User) {
                $texts[] = $message->text();
            }
        }

        return $texts;
    }

    /** @return list<string> */
    private function roles(Agent $agent): array
    {
        return array_map(
            static fn(Message $message): string => $message->role->value,
            $agent->messages(),
        );
    }
}
