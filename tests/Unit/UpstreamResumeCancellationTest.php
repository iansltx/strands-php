<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Hooks\BeforeToolsEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\StopReason;
use Strands\Messages\ToolResultBlock;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class UpstreamResumeCancellationTest extends TestCase
{
    public function testCancelledResumeBeforeToolsKeepsThePendingInterrupt(): void
    {
        $toolRuns = 0;
        $agent = $this->interruptingAgent($toolRuns);

        $interrupted = $agent->invoke('go', new InvokeOptions(invocationState: ['trace' => 'seed']));

        self::assertSame(StopReason::Interrupt, $interrupted->stopReason);
        self::assertSame(0, $toolRuns);
        self::assertCount(2, $agent->messages());

        $cancelResume = true;
        $agent->addHook(BeforeToolsEvent::class, static function () use (&$cancelResume, $agent): void {
            if ($cancelResume) {
                $cancelResume = false;
                $agent->cancel();
            }
        });

        $cancelled = $agent->resume(['approval-1' => 'yes']);

        self::assertSame(StopReason::Cancelled, $cancelled->stopReason);
        self::assertSame(0, $toolRuns);
        self::assertTrue($agent->isInterrupted());
        self::assertCount(2, $agent->messages());
        self::assertSame('approval-1', $agent->interrupts()[0]->id);

        $resumed = $agent->resume(['approval-1' => 'yes']);

        self::assertSame(StopReason::EndTurn, $resumed->stopReason);
        self::assertSame('approved', $resumed->text());
        self::assertSame(1, $toolRuns);
        self::assertFalse($agent->isInterrupted());
        self::assertInstanceOf(ToolResultBlock::class, $agent->messages()[2]->content[0]);
    }

    public function testAToolThatFinishesAfterCancellationDoesNotStayInterrupted(): void
    {
        $toolRuns = 0;
        $agent = $this->interruptingAgent($toolRuns, static function (ToolContext $context) use (&$toolRuns): string {
            $toolRuns++;
            $context->agent->cancel();

            return 'sent';
        });

        $agent->invoke('go', new InvokeOptions(invocationState: ['trace' => 'seed']));
        $cancelled = $agent->resume(['approval-1' => 'yes']);

        self::assertSame(StopReason::Cancelled, $cancelled->stopReason);
        self::assertSame(1, $toolRuns);
        self::assertFalse($agent->isInterrupted());
        self::assertInstanceOf(ToolResultBlock::class, $agent->messages()[2]->content[0]);

        $followUp = $agent->invoke('what happened?');

        self::assertSame(StopReason::EndTurn, $followUp->stopReason);
        self::assertSame('approved', $followUp->text());
        self::assertSame(1, $toolRuns);
    }

    /** @param \Closure(ToolContext): string|null $onRun */
    private function interruptingAgent(int &$toolRuns, ?\Closure $onRun = null): Agent
    {
        return new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::toolUse('ping', 'tool-1', '{}'),
                Events::text('approved'),
            ]),
            tools: [
                new FunctionTool(
                    'ping',
                    'Returns pong.',
                    ['type' => 'object'],
                    static function (array $_input, ToolContext $context) use (&$toolRuns, $onRun): string {
                        if ($onRun instanceof \Closure) {
                            return $onRun($context);
                        }
                        $toolRuns++;

                        return 'pong';
                    },
                ),
            ],
            hooks: [
                BeforeToolCallEvent::class => static function (object $event): void {
                    if (!$event instanceof BeforeToolCallEvent) {
                        return;
                    }
                    $interrupts = $event->agent->interrupts();
                    if ($interrupts === [] || $interrupts[0]->response === null) {
                        throw new InterruptException(new Interrupt('approval-1', 'approval', [
                            'tool' => $event->toolUse->name,
                        ]));
                    }
                },
            ],
        ));
    }
}
