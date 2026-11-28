<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Injection\InjectionContext;
use Strands\Injection\InjectionTrigger;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Messages\InjectedBlock;
use Strands\Messages\Message;
use Strands\Tests\Fixtures\UpstreamInjectionRecordingModel;
use Strands\Tools\FunctionTool;
use Strands\VendedPlugins\ContextInjector;

final class UpstreamToolingInjectionTest extends TestCase
{
    public function testInjectedContentStaysInDurableHistoryWithItsSource(): void
    {
        $model = $this->recordingModel();
        $agent = new Agent(new AgentConfig($model, plugins: [
            new ContextInjector(static fn(InjectionContext $context): string => 'context for ' . $context->agent->name()),
        ]));

        $agent->invoke('question');

        self::assertSame("question\n\ncontext for Strands Agent", $model->inputs[0][0]->text());
        self::assertSame('question', $agent->messages()[0]->text());
        self::assertCount(2, $agent->messages()[0]->content);
        self::assertEquals(new InjectedBlock('context for Strands Agent', 'strands:context-injector'), $agent->messages()[0]->content[1]);
        self::assertEquals($agent->messages(), $agent->takeSnapshot()->messages);
    }

    public function testUserTurnSkipsToolResultsWhileEveryTurnInjectsThem(): void
    {
        foreach ([InjectionTrigger::UserTurn, InjectionTrigger::EveryTurn] as $trigger) {
            $model = $this->recordingModel(true);
            $agent = new Agent(new AgentConfig(
                $model,
                tools: [FunctionTool::fromCallable(static fn(): string => 'result', 'lookup')],
                plugins: [new ContextInjector(static fn(): string => 'context', trigger: $trigger)]
            ));
            $agent->invoke('question');
            $last = $model->inputs[1][count($model->inputs[1]) - 1];

            self::assertCount($trigger === InjectionTrigger::EveryTurn ? 2 : 1, $last->content);
            self::assertCount($trigger === InjectionTrigger::EveryTurn ? 2 : 1, $agent->messages()[2]->content);
            self::assertSame('question', $model->inputs[1][0]->text());
        }
    }

    public function testMultipleInjectorsMarkTheirDynamicCacheTail(): void
    {
        $model = $this->recordingModel();
        $agent = new Agent(new AgentConfig($model, plugins: [
            new ContextInjector(static fn(): string => 'first', pluginName: 'first'),
            new ContextInjector(static fn(): string => 'second', pluginName: 'second'),
        ]));

        $agent->invoke('question');

        self::assertSame(2, $model->options[0]?->dynamicTrailingBlocks);
        self::assertSame("question\n\nfirst\n\nsecond", $model->inputs[0][0]->text());
    }

    public function testCallbackFailuresSkipInjectionAndProceedWithModel(): void
    {
        $model = $this->recordingModel();
        $agent = new Agent(new AgentConfig($model, plugins: [new ContextInjector(static function (): string {
            throw new \RuntimeException('unavailable context');
        })]));

        self::assertSame('done', $agent->invoke('question')->text());
        self::assertSame('question', $model->inputs[0][0]->text());
    }

    public function testModelRetryReusesTheStoredInjection(): void
    {
        $model = $this->recordingModel();
        $renders = 0;
        $agent = new Agent(new AgentConfig($model, plugins: [
            new ContextInjector(static function () use (&$renders): string {
                return 'render ' . ++$renders;
            }),
        ]));
        $agent->addHook(AfterModelCallEvent::class, static function (object $event): void {
            if ($event instanceof AfterModelCallEvent) {
                $event->retry = $event->attemptCount === 1;
            }
        });
        $agent->invoke('question');

        self::assertSame(1, $renders);
        self::assertEquals($model->inputs[0], $model->inputs[1]);
        self::assertSame(1, $model->options[1]?->dynamicTrailingBlocks);
    }

    private function recordingModel(bool $tools = false): UpstreamInjectionRecordingModel
    {
        return new UpstreamInjectionRecordingModel($tools);
    }
}
