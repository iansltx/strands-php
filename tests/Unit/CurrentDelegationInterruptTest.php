<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\AgentEvent;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Limits;
use Strands\Agent\Snapshot;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\StopReason;
use Strands\Messages\ToolResultBlock;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class CurrentDelegationInterruptTest extends TestCase
{
    public function testFreshParentRestoresChildAndResumesOnlyOutstandingToolCalls(): void
    {
        $calls = [];
        $permit = new FunctionTool('apply', 'Apply an approved action.', ['type' => 'object'], static function () use (&$calls): string {
            $calls[] = 'child';

            return 'applied';
        });
        $sibling = new FunctionTool('first', 'Perform the first action.', ['type' => 'object'], static function () use (&$calls): string {
            $calls[] = 'sibling';

            return 'first done';
        });
        $answers = [];
        $makeChild = static function (ScriptedModel $model) use ($permit, &$answers): Agent {
            $child = new Agent(new AgentConfig($model, tools: [$permit]));
            foreach (['primary', 'secondary'] as $approval) {
                $child->addHook(BeforeToolCallEvent::class, static function (object $event) use ($approval, &$answers): void {
                    self::assertInstanceOf(BeforeToolCallEvent::class, $event);
                    foreach ($event->agent->interrupts() as $interrupt) {
                        if ($interrupt->id === $approval && $interrupt->response !== null) {
                            $answers[$approval] = $interrupt->response;

                            return;
                        }
                    }

                    throw new InterruptException(new Interrupt($approval, $approval, ['tool' => $event->toolUse->name]));
                });
            }

            return $child;
        };

        $first = Events::toolUse('first', 'one', '{}');
        $delegate = Events::toolUse('child', 'child/a:b', '{"input":"go"}');
        $batch = array_merge(array_slice($first, 0, 4), array_slice($delegate, 1, 3), array_slice($first, 4));
        $child = $makeChild(new ScriptedModel([Events::toolUse('apply', 'act', '{}')]));
        $parent = new Agent(new AgentConfig(new ScriptedModel([$batch]), tools: [$sibling, $child->asTool(name: 'child')]));
        $stream = $parent->stream('start', new InvokeOptions(limits: new Limits(turns: 4)));
        $events = iterator_to_array($stream, false);
        $halted = $stream->getReturn();

        self::assertSame(StopReason::Interrupt, $halted->stopReason);
        self::assertSame(['sibling'], $calls);
        self::assertSame([], $child->messages());
        self::assertSame([
            'v1:agent_as_tool:child%2Fa%3Ab:primary',
            'v1:agent_as_tool:child%2Fa%3Ab:secondary',
        ], array_column($halted->interrupts, 'id'));
        self::assertNotEmpty(array_filter($events, static fn (object $event): bool => $event instanceof AgentEvent && $event->type === 'toolStreamUpdate'));
        self::assertSame(2, $halted->invocationContext?->turnsTaken());

        $childModel = new ScriptedModel([Events::text('child done')]);
        $parentModel = new ScriptedModel([Events::text('parent done')]);
        $resumedChild = $makeChild($childModel);
        $resumed = new Agent(new AgentConfig($parentModel, tools: [$sibling, $resumedChild->asTool(name: 'child')]));
        $resumed->loadSnapshot(Snapshot::fromDict(Json::decodeObject(Json::encode($parent->takeSnapshot()->toDict()))));

        $partial = $resumed->resume([$halted->interrupts[0]->id => false]);
        self::assertSame(StopReason::Interrupt, $partial->stopReason);
        self::assertSame([$halted->interrupts[1]->id], array_column($partial->interrupts, 'id'));
        self::assertSame(['sibling'], $calls);
        self::assertSame(0, $childModel->calls);

        $result = $resumed->resume([$halted->interrupts[1]->id => 0]);
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame('parent done', $result->text());
        self::assertSame(['primary' => false, 'secondary' => 0], $answers);
        self::assertSame(['sibling', 'child'], $calls);
        self::assertSame(1, $childModel->calls);
        self::assertSame(1, $parentModel->calls);
        self::assertSame(4, $result->invocationContext?->turnsTaken());
        self::assertFalse($resumed->isInterrupted());
        self::assertSame([], $resumedChild->messages());
        self::assertArrayNotHasKey('context', $resumed->takeSnapshot()->interruptState);
    }

    public function testPreservedChildReceivesSequentialApprovalsInProcess(): void
    {
        $runs = 0;
        $approval = new FunctionTool('ask', 'Require two approvals.', ['type' => 'object'], static function (
            array $input,
            ToolContext $context,
        ) use (&$runs): string {
            $one = $context->interrupt('one');
            $two = $context->interrupt('two');
            self::assertSame(true, $one);
            self::assertSame('ok', $two);
            $runs++;

            return 'allowed';
        });
        $child = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse('ask', 'inside', '{}'),
            Events::text('child done'),
        ]), tools: [$approval]));
        $parent = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse('child', 'outside', '{"input":"go"}'),
            Events::text('parent done'),
        ]), tools: [$child->asTool(name: 'child', preserveContext: true)]));

        $first = $parent->invoke('start');
        self::assertSame('one', $first->interrupts[0]->name);
        self::assertArrayNotHasKey('context', $parent->takeSnapshot()->interruptState);
        $second = $parent->resume([$first->interrupts[0]->id => true]);
        self::assertSame('two', $second->interrupts[0]->name);
        $finished = $parent->resume([$second->interrupts[0]->id => 'ok']);

        self::assertSame(1, $runs);
        self::assertSame('parent done', $finished->text());
        self::assertCount(4, $child->messages());
    }

    public function testRefusedChildProducesAnErrorToolResultAndTheParentContinues(): void
    {
        $child = new Agent(new AgentConfig(new ScriptedModel([Events::text('partial', StopReason::fromProvider('refusal'))])));
        $parent = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse('child', 'outside', '{"input":"go"}'),
            Events::text('parent done'),
        ]), tools: [$child->asTool(name: 'child', delegate: true)]));

        $result = $parent->invoke('start');
        $toolResult = $parent->messages()[2]->content[0];

        self::assertInstanceOf(ToolResultBlock::class, $toolResult);
        self::assertSame('error', $toolResult->status);
        self::assertStringContainsString("Partial output:\npartial", Json::decodeObject(Json::encode($toolResult))['toolResult']['content'][0]['text']);
        self::assertSame('parent done', $result->text());
    }
}
