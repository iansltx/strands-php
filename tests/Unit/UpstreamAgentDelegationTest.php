<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\StopReason;
use Strands\Models\Model;
use Strands\Models\StreamOptions;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;

final class UpstreamAgentDelegationTest extends TestCase
{
    public function testDelegateStopsTheParentWithTheChildContent(): void
    {
        $childModel = new ScriptedModel([Events::text('answer')]);
        $child = new Agent(new AgentConfig($childModel, name: 'Researcher', description: 'Finds information'));
        $tool = $child->asTool(delegate: true);
        $parentModel = new ScriptedModel([
            Events::toolUse($tool->name(), 'tool-1', '{"input":"hi"}'),
            Events::text('should not run'),
        ]);
        $parent = new Agent(new AgentConfig($parentModel, tools: [$tool]));

        $result = $parent->invoke('go');

        self::assertStringContainsString('final answer', $tool->description());
        self::assertSame(StopReason::EndTurn, $result->stopReason);
        self::assertSame('answer', $result->text());
        self::assertSame(1, $parentModel->calls);
        self::assertSame(1, $childModel->calls);
    }

    public function testADelegationToolMustBeTheOnlyToolInTheTurn(): void
    {
        $child = new Agent(new AgentConfig(new ScriptedModel([Events::text('answer')]), name: 'Researcher'));
        $delegate = $child->asTool(delegate: true);
        $otherRuns = 0;
        $other = new FunctionTool('other', 'Other tool.', ['type' => 'object'], static function () use (&$otherRuns): string {
            $otherRuns++;

            return 'other';
        });
        $first = Events::toolUse($delegate->name(), 'one', '{"input":"hi"}');
        $second = Events::toolUse('other', 'two', '{}');
        $batch = array_merge(array_slice($first, 0, 4), array_slice($second, 1, 3), array_slice($first, 4));
        $parentModel = new ScriptedModel([$batch, Events::text('done')]);
        $parent = new Agent(new AgentConfig($parentModel, tools: [$delegate, $other]));

        $result = $parent->invoke('go');

        self::assertSame('done', $result->text());
        self::assertSame(0, $otherRuns);
        self::assertCount(0, $child->messages());
        self::assertSame(2, $parentModel->calls);
        $toolResult = $parent->messages()[2]->content[0]->toArray();
        self::assertStringContainsString('only tool', $toolResult['toolResult']['content'][0]['text']);
    }

    public function testBlankDelegationDoesNotEndTheTurn(): void
    {
        $child = new Agent(new AgentConfig(new ScriptedModel([Events::text('')]), name: 'Researcher'));
        $tool = $child->asTool(delegate: true);
        $parentModel = new ScriptedModel([
            Events::toolUse($tool->name(), 'tool-1', '{"input":"hi"}'),
            Events::text('after'),
        ]);
        $parent = new Agent(new AgentConfig($parentModel, tools: [$tool]));

        $result = $parent->invoke('go');

        self::assertSame('after', $result->text());
        self::assertSame(2, $parentModel->calls);
    }

    public function testStatefulModelsRejectDelegationTools(): void
    {
        $child = new Agent(new AgentConfig(new ScriptedModel([Events::text('answer')]), name: 'Researcher'));
        $tool = $child->asTool(delegate: true);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stateful models');
        new Agent(new AgentConfig($this->statefulModel(), tools: [$tool]));
    }

    private function statefulModel(): Model
    {
        return new class extends Model {
            public function __construct()
            {
                parent::__construct();
            }

            public function isStateful(): bool
            {
                return true;
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                return [];
            }
        };
    }
}
