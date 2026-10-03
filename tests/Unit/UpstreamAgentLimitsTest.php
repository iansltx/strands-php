<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Limits;
use Strands\Messages\StopReason;
use Strands\Messages\ToolResultBlock;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\Usage;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class UpstreamAgentLimitsTest extends TestCase
{
    public function testTurnBudgetFinishesToolResultsAndDoesNotInvokeNextModel(): void
    {
        $model = new ScriptedModel([Events::toolUse('unknown', 'one', '{}')]);
        $agent = new Agent(new AgentConfig($model));
        $result = $agent->invoke('work', new InvokeOptions(limits: new Limits(turns: 1)));

        self::assertSame(StopReason::LimitTurns, $result->stopReason);
        self::assertSame(1, $model->calls);
        self::assertInstanceOf(ToolResultBlock::class, $result->lastMessage->content[0]);
        self::assertCount(3, $result->messages);
    }

    public function testTokenBudgetPriorityAndSoftOvershoot(): void
    {
        foreach (
            [
            [new Limits(outputTokens: 2), StopReason::LimitOutputTokens],
            [new Limits(outputTokens: 2, totalTokens: 4), StopReason::LimitTotalTokens],
            [new Limits(turns: 1, outputTokens: 2, totalTokens: 4), StopReason::LimitTurns],
            ] as [$limits, $reason]
        ) {
            $events = Events::toolUse('unknown', 'one', '{}');
            $events[] = new ModelMetadataEvent(new Usage(20, 10));
            $model = new ScriptedModel([$events]);
            $agent = new Agent(new AgentConfig($model));
            $result = $agent->invoke('work', new InvokeOptions(limits: $limits));

            self::assertSame($reason, $result->stopReason);
            self::assertSame(1, $model->calls);
            self::assertSame(10, $result->metrics->accumulatedUsage->outputTokens);
        }
    }

    public function testBudgetsResetForEachInvocationAndNormalEndTurnWins(): void
    {
        $model = new ScriptedModel([
            Events::toolUse('unknown', 'one', '{}'),
            Events::toolUse('unknown', 'two', '{}'),
            Events::text('done'),
        ]);
        $agent = new Agent(new AgentConfig($model));
        $options = new InvokeOptions(limits: new Limits(turns: 1));
        self::assertSame(StopReason::LimitTurns, $agent->invoke('one', $options)->stopReason);
        self::assertSame(StopReason::LimitTurns, $agent->invoke('two', $options)->stopReason);
        self::assertSame(StopReason::EndTurn, $agent->invoke('three', $options)->stopReason);
        self::assertSame(3, $model->calls);
    }

    public function testNonPositiveBudgetsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Limits(turns: 0);
    }

    public function testProviderStopReasonMappings(): void
    {
        self::assertSame(StopReason::LimitTurns, StopReason::fromProvider('limit_turns'));
        self::assertSame(StopReason::LimitOutputTokens, StopReason::fromProvider('limit_output_tokens'));
        self::assertSame(StopReason::LimitTotalTokens, StopReason::fromProvider('limit_total_tokens'));
    }
}
