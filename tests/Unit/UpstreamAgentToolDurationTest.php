<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;

final class UpstreamAgentToolDurationTest extends TestCase
{
    public function testExecutionAndRetryExposeSeparateDurations(): void
    {
        $calls = 0;
        $durations = [];
        $tool = new FunctionTool('work', 'Work.', ['type' => 'object'], static function () use (&$calls): string {
            $calls++;
            return 'done';
        });
        $agent = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse('work', 'one', '{}'), Events::text('finished'),
        ]), tools: [$tool]));
        $agent->addHook(AfterToolCallEvent::class, static function (object $event) use (&$durations): void {
            self::assertInstanceOf(AfterToolCallEvent::class, $event);
            self::assertNotNull($event->duration);
            self::assertGreaterThanOrEqual(0.0, $event->duration);
            $durations[] = $event->duration;
            $event->retry = count($durations) === 1;
        });

        self::assertSame('finished', $agent->invoke('work')->text());
        self::assertSame(2, $calls);
        self::assertCount(2, $durations);
    }

    public function testCancelledToolHasNoDuration(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse('missing', 'one', '{}'), Events::text('finished'),
        ])));
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(BeforeToolCallEvent::class, $event);
            $event->cancel = true;
        });
        $called = false;
        $agent->addHook(AfterToolCallEvent::class, static function (object $event) use (&$called): void {
            self::assertInstanceOf(AfterToolCallEvent::class, $event);
            $called = true;
            self::assertNull($event->duration);
            self::assertNotNull($event->cancelMessage);
        });

        $agent->invoke('work');
        self::assertTrue($called);
    }

    public function testFailedToolHasDuration(): void
    {
        $agent = new Agent(new AgentConfig(new ScriptedModel([
            Events::toolUse('missing', 'one', '{}'), Events::text('finished'),
        ])));
        $agent->addHook(AfterToolCallEvent::class, static function (object $event): void {
            self::assertInstanceOf(AfterToolCallEvent::class, $event);
            self::assertSame('error', $event->result->status);
            self::assertNotNull($event->duration);
            self::assertGreaterThanOrEqual(0.0, $event->duration);
        });
        $agent->invoke('work');
    }
}
