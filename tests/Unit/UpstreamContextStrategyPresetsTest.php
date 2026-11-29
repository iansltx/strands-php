<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\Offload;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\StrategyPresets;
use Strands\ContextManager\Strategies\DropStrategy;
use Strands\ContextManager\Strategies\SummarizeStrategy;
use Strands\ContextManager\Strategies\TruncateStrategy;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\TokenCountingModel;

final class UpstreamContextStrategyPresetsTest extends TestCase
{
    public function testPresetNamesMatchUpstreamOrder(): void
    {
        self::assertSame(
            ['proactive_summarization', 'large_tool_offloading', 'overflow_protection', 'stale_tool_cleanup', 'deferred_tool_loading'],
            StrategyPresets::PRESET_NAMES,
        );
    }

    public function testProactiveSummarizationPresetResolvesUpstreamConditions(): void
    {
        [$strategy] = StrategyPresets::resolvePreset('proactive_summarization');

        self::assertInstanceOf(SummarizeStrategy::class, $strategy);
        self::assertSame('offload:summarize', $strategy->name());
        self::assertSame(OffloadTarget::Any, $strategy->target());
        self::assertNull($strategy->threshold());
        self::assertSame(0.7, $strategy->utilizationThreshold());
        self::assertSame(0.7, $strategy->preserveRecent());
    }

    public function testLargeToolOffloadingPresetResolvesUpstreamConditions(): void
    {
        [$strategy] = StrategyPresets::resolvePreset('large_tool_offloading');

        self::assertInstanceOf(TruncateStrategy::class, $strategy);
        self::assertSame('offload:truncate', $strategy->name());
        self::assertSame(OffloadTarget::ToolResults, $strategy->target());
        self::assertSame(2500, $strategy->threshold());
        self::assertNull($strategy->utilizationThreshold());
        self::assertSame(0.0, $strategy->preserveRecent());
        self::assertSame(1000, $strategy->config()->previewTokens);
    }

    public function testOverflowProtectionPresetResolvesUpstreamConditions(): void
    {
        [$strategy] = StrategyPresets::resolvePreset('overflow_protection');

        self::assertInstanceOf(DropStrategy::class, $strategy);
        self::assertSame('offload:drop', $strategy->name());
        self::assertSame(OffloadTarget::Any, $strategy->target());
        self::assertNull($strategy->threshold());
        self::assertSame(1.0, $strategy->utilizationThreshold());
        self::assertSame(4.0, $strategy->preserveRecent());
    }

    public function testStaleToolCleanupPresetResolvesUpstreamConditions(): void
    {
        [$strategy] = StrategyPresets::resolvePreset('stale_tool_cleanup');

        self::assertInstanceOf(DropStrategy::class, $strategy);
        self::assertSame('offload:drop', $strategy->name());
        self::assertSame(OffloadTarget::ToolResults, $strategy->target());
        self::assertNull($strategy->threshold());
        self::assertNull($strategy->utilizationThreshold());
        self::assertSame(5.0, $strategy->preserveRecent());
    }

    public function testUnknownPresetListsAllValidNames(): void
    {
        try {
            StrategyPresets::resolvePreset('bogus_preset');
            self::fail('Unknown preset should throw.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                'Unknown strategy preset: "bogus_preset". Valid presets: '
                . 'proactive_summarization, large_tool_offloading, overflow_protection, stale_tool_cleanup, deferred_tool_loading',
                $exception->getMessage(),
            );
        }
    }

    public function testResolveStrategiesExpandsPresetsAndKeepsInstancesInOrder(): void
    {
        $custom = Offload::drop(OffloadTarget::ToolResultErrors)->when(threshold: 500);
        $resolved = StrategyPresets::resolveStrategies(['stale_tool_cleanup', $custom]);

        self::assertCount(2, $resolved);
        self::assertInstanceOf(DropStrategy::class, $resolved[0]);
        self::assertSame(5.0, $resolved[0]->preserveRecent());
        self::assertSame($custom, $resolved[1]);

        $strings = StrategyPresets::resolveStrategies(['overflow_protection', 'stale_tool_cleanup']);
        self::assertCount(2, $strings);
        self::assertInstanceOf(DropStrategy::class, $strings[0]);
        self::assertSame(4.0, $strings[0]->preserveRecent());
        self::assertInstanceOf(DropStrategy::class, $strings[1]);

        self::assertSame([], StrategyPresets::resolveStrategies([]));
    }

    public function testProactiveSummarizationPresetOnlyFiresAboveItsUtilizationCondition(): void
    {
        [$strategy] = StrategyPresets::resolvePreset('proactive_summarization');
        $agent = new Agent(new AgentConfig(new TokenCountingModel(null, [Events::text('PRESET SUMMARY')])));
        $messages = self::alternating(10);

        $below = new ContextState($messages, $agent, 0.69);
        self::assertFalse($strategy->apply($below));
        self::assertSame($messages, $below->messages, 'Below 0.7 utilization the preset is a no-op.');

        $at = new ContextState($messages, $agent, 0.71);
        self::assertTrue($strategy->apply($at));
        self::assertSame($messages[0], $at->messages[0]);
        self::assertStringContainsString('[Summarized:', $at->messages[1]->text());
        self::assertStringContainsString('PRESET SUMMARY', $at->messages[1]->text());
    }

    public function testOverflowProtectionPresetFiresAtFullUtilizationAndDropsTheOldestNonHeadMessages(): void
    {
        [$strategy] = StrategyPresets::resolvePreset('overflow_protection');
        $agent = new Agent(new AgentConfig(new TokenCountingModel()));
        $messages = self::alternating(8);

        $below = new ContextState($messages, $agent, 0.99);
        self::assertFalse($strategy->apply($below));

        $at = new ContextState($messages, $agent, 1.0);
        self::assertTrue($strategy->apply($at));
        self::assertCount(6, $at->messages, 'The head and four newest matches survive beside an assistant marker.');
        self::assertSame($messages[0], $at->messages[0]);
        self::assertSame('[Dropped: earlier messages, ~3 tokens]', $at->messages[1]->text());
        self::assertSame('u4', $at->messages[2]->text());
        self::assertSame('a5', $at->messages[3]->text());
        self::assertSame('u6', $at->messages[4]->text());
        self::assertSame('a7', $at->messages[5]->text());
    }

    public function testLargeToolOffloadingPresetTruncatesOnlyResultsAboveTheThreshold(): void
    {
        [$strategy] = StrategyPresets::resolvePreset('large_tool_offloading');
        $big = new ToolResultBlock('tu-1', 'success', [new TextBlock(str_repeat('x', 12000))]);
        $small = new ToolResultBlock('tu-2', 'success', [new TextBlock(str_repeat('y', 2000))]);
        $smallMessage = Message::user($small);
        $context = new ContextState(
            [Message::user($big), $smallMessage],
            new Agent(new AgentConfig(TokenCountingModel::perBlock([spl_object_id($big) => 3000]))),
            0.1,
        );

        self::assertTrue($strategy->apply($context));

        $truncated = $context->messages[0]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $truncated);
        self::assertSame('tu-1', $truncated->toolUseId);
        self::assertStringStartsWith('[Truncated: 1 block, ~', self::resultText($truncated));
        self::assertSame($smallMessage, $context->messages[1], 'Tool results under 2500 tokens stay.');
    }

    public function testStaleToolCleanupPresetDropsAllButTheMostRecentMatchingResults(): void
    {
        [$strategy] = StrategyPresets::resolvePreset('stale_tool_cleanup');
        $head = Message::user('task');
        $messages = [$head];
        for ($index = 0; $index < 7; $index++) {
            $messages[] = Message::user(new ToolResultBlock(
                'tu-' . $index,
                'success',
                [new TextBlock('result ' . $index)],
            ));
        }
        $context = new ContextState($messages, new Agent(new AgentConfig(new TokenCountingModel())), 0.1);

        self::assertTrue($strategy->apply($context));

        self::assertSame($head, $context->messages[0]);
        $droppedFirst = $context->messages[1]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $droppedFirst);
        self::assertSame('[Dropped: ~1 tokens]', self::resultText($droppedFirst));
        $droppedSecond = $context->messages[2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $droppedSecond);
        self::assertSame('[Dropped: ~1 tokens]', self::resultText($droppedSecond));
        $keptOldFirst = $context->messages[3]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $keptOldFirst);
        self::assertSame(
            'result 2',
            self::resultText($keptOldFirst),
            'preserveRecent 5 keeps the newest five matches.',
        );
        $keptNewest = $context->messages[7]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $keptNewest);
        self::assertSame('result 6', self::resultText($keptNewest));
    }

    private static function resultText(ToolResultBlock $block): string
    {
        $sub = $block->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $sub);

        return $sub->text;
    }

    /**
     * @return list<Message>
     */
    private static function alternating(int $count): array
    {
        $messages = [];
        for ($index = 0; $index < $count; $index++) {
            $role = $index % 2 === 0 ? Role::User : Role::Assistant;
            $label = ($index % 2 === 0 ? 'u' : 'a') . $index;
            $messages[] = new Message($role, [new TextBlock($label)], null, 'm-' . $index);
        }

        return $messages;
    }
}
