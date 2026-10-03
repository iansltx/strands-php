<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\ToolUseBlock;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\ToolContext;
use Strands\Agent\StateStore;
use Strands\VendedTools\SleepTool;

final class UpstreamToolingSleepTest extends TestCase
{
    public function testValidDurationUsesInjectedWaitAndRejectsInvalidInputsBeforeCallback(): void
    {
        $waits = [];
        $tool = new SleepTool(maxDuration: 2.0, sleep: static function (float $seconds) use (&$waits): void {
            $waits[] = $seconds;
        });
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), tools: [$tool]));

        self::assertSame('success', $agent->callToolResult('sleep', ['duration' => 1.25])->status);
        foreach ([-1, 3, true, '1', INF, NAN] as $duration) {
            $context = new ToolContext(new ToolUseBlock('call', 'sleep', ['duration' => $duration]), $agent, new StateStore());
            $stream = $tool->stream($context);
            iterator_to_array($stream, false);
            self::assertSame('error', $stream->getReturn()->status);
        }
        self::assertSame([1.25], $waits);
    }

    public function testMaximumDurationMustBePositiveAndFinite(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SleepTool(maxDuration: INF);
    }

    public function testZeroDurationCompletesWithoutWaiting(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), tools: [new SleepTool()]));

        self::assertSame('success', $agent->callToolResult('sleep', ['duration' => 0])->status);
    }
}
