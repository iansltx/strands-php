<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\Offload;
use Strands\ContextManager\OffloadConditions;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\StrategyPresets;
use Strands\ContextManager\Strategies\DropStrategy;
use Strands\ContextManager\TruncateConfig;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tests\Fixtures\TokenCountingModel;

final class CurrentContextOffloadConditionsTest extends TestCase
{
    #[DataProvider('utilizationGates')]
    public function testUtilizationGatesBlockOffloadWithoutChangingItsGranularity(int|float|string $gate): void
    {
        $small = new TextBlock('the first block fits');
        $large = new TextBlock('the second and third blocks exceed the threshold');
        $model = TokenCountingModel::perBlock([spl_object_id($small) => 100, spl_object_id($large) => 101], 1, 8000);
        $agent = new Agent(new AgentConfig($model));
        $strategy = Offload::drop(OffloadTarget::UserText)->when(contextUtilization: $gate, blockThreshold: '1.25%');
        $strategy->init($agent, null);
        $messages = [Message::user($large), Message::user([$small, $large]), Message::user($large)];
        $below = new ContextState($messages, $agent, 0.124);
        $at = new ContextState($messages, $agent, 0.125);

        self::assertFalse($strategy->apply($below));
        self::assertSame($messages, $below->messages);
        self::assertTrue($strategy->apply($at));
        self::assertSame($messages[0], $at->messages[0]);
        self::assertSame($small, $at->messages[1]->content[0]);
        self::assertSame('[Dropped: ~101 tokens]', $at->messages[1]->content[1]->toArray()['text']);
        self::assertSame($messages[2], $at->messages[2]);
    }

    /** @return iterable<string, array{float|int|string}> */
    public static function utilizationGates(): iterable
    {
        yield 'decimal percentage' => ['12.5%'];
        yield 'fraction' => [0.125];
        yield 'absolute tokens' => [1000];
    }

    public function testMediaTargetOnlyChangesOldStandaloneMediaEvenIfUnmeasured(): void
    {
        $image = new ImageBlock('png', ['bytes' => 'synthetic pixels']);
        $nested = new ToolResultBlock('call', 'success', [$image]);
        $text = new TextBlock('keep the narrative');
        $messages = [Message::user($image), Message::user([$image, $text, $nested]), Message::user($image)];
        $model = new TokenCountingModel(static fn (): int => 0);
        $context = new ContextState($messages, new Agent(new AgentConfig($model)), 0.8);
        $strategy = Offload::drop(OffloadTarget::Media)->when(contextUtilization: '80%', blockThreshold: 150);

        self::assertTrue($strategy->apply($context));

        self::assertSame($messages[0], $context->messages[0]);
        self::assertSame('[Dropped: image, removed from context after it was received]', $context->messages[1]->content[0]->toArray()['text']);
        self::assertSame($text, $context->messages[1]->content[1]);
        self::assertSame($nested, $context->messages[1]->content[2]);
        self::assertSame($messages[2], $context->messages[2]);
    }

    public function testPreserveRecentPercentageRoundsUpWithoutFloatingPointDrift(): void
    {
        $messages = [Message::assistant('task')];
        for ($index = 0; $index < 100; $index++) {
            $messages[] = Message::user('match ' . $index);
        }
        $messages[] = Message::assistant('latest');
        $context = new ContextState($messages, new Agent(new AgentConfig(new TokenCountingModel())), 0.1);

        self::assertTrue(Offload::drop(OffloadTarget::UserText)->when(preserveRecent: '7%')->apply($context));

        self::assertSame('[Dropped: ~1 tokens]', $context->messages[93]->text());
        self::assertSame(array_slice($messages, 94), array_slice($context->messages, 94));
        self::assertSame($messages[0], $context->messages[0]);
    }

    public function testWholeMessageTruncateUsesThePreviewBudgetAtBothEnds(): void
    {
        $messages = [
            Message::user('task'),
            Message::assistant('older preview'),
            Message::user('elide one'),
            Message::assistant('elide two'),
            Message::user('newer preview'),
            Message::assistant('latest'),
        ];
        $model = new TokenCountingModel(static fn (): int => 2);
        $context = new ContextState($messages, new Agent(new AgentConfig($model)), 0.7);
        $strategy = Offload::truncate(OffloadTarget::Any, new TruncateConfig(5))->when(contextUtilization: '70%');

        self::assertTrue($strategy->apply($context));

        self::assertCount(4, $context->messages);
        self::assertSame($messages[0], $context->messages[0]);
        self::assertSame($messages[1]->content[0], $context->messages[1]->content[0]);
        $marker = $context->messages[1]->content[1];
        self::assertInstanceOf(OffloadedBlock::class, $marker);
        self::assertSame(4, $marker->tokens);
        self::assertSame($messages[4], $context->messages[2]);
        self::assertSame($messages[5], $context->messages[3]);
    }

    /** @param \Closure(): OffloadConditions $build */
    #[DataProvider('invalidConditions')]
    public function testInvalidCanonicalConditionsAreRejected(\Closure $build, string $field): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($field);
        $build();
    }

    /** @return iterable<string, array{\Closure(): OffloadConditions, string}> */
    public static function invalidConditions(): iterable
    {
        yield 'utilization written as whole percent' => [static fn () => new OffloadConditions(contextUtilization: 80), 'contextUtilization'];
        yield 'utilization over full window' => [static fn () => new OffloadConditions(contextUtilization: '101%'), 'contextUtilization'];
        yield 'nonpositive threshold' => [static fn () => new OffloadConditions(blockThreshold: 0), 'blockThreshold'];
        yield 'full-window threshold' => [static fn () => new OffloadConditions(blockThreshold: '100%'), 'blockThreshold'];
        yield 'preserve everything' => [static fn () => new OffloadConditions(preserveRecent: '100%'), 'preserveRecent'];
        yield 'ambiguous number' => [static fn () => new OffloadConditions(preserveRecent: '7'), 'preserveRecent'];
    }

    public function testAbsoluteUtilizationCannotExceedTheContextWindow(): void
    {
        $agent = new Agent(new AgentConfig(new TokenCountingModel(contextWindowLimit: 1000)));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds the model context window');
        Offload::drop(OffloadTarget::Any)->when(contextUtilization: 1001)->init($agent, null);
    }

    public function testPercentageThresholdMustExceedTruncatePreviewAfterResolution(): void
    {
        $agent = new Agent(new AgentConfig(new TokenCountingModel(contextWindowLimit: 20_000)));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('threshold (1000) must be greater');
        Offload::truncate(OffloadTarget::ToolResults)->when(blockThreshold: '5%')->init($agent, null);
    }

    public function testWholeMessageTruncationDisallowsASizeThreshold(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not accept blockThreshold');
        Offload::truncate(OffloadTarget::Any)->when(blockThreshold: 2000);
    }

    public function testWholeMessageTargetRequiresAConditionAtInit(): void
    {
        $agent = new Agent(new AgentConfig(new TokenCountingModel()));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('whole-message');
        Offload::drop(OffloadTarget::Any)->init($agent, null);
    }

    public function testMediaSizeThresholdAloneCannotTriggerEagerOffloading(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('media offload strategy');
        Offload::drop(OffloadTarget::Media)->when(blockThreshold: 1000);
    }

    public function testToolExclusionsSubtractOnlyFromTheExplicitIncludes(): void
    {
        $messages = [];
        foreach (['excluded', 'included', 'other'] as $tool) {
            $messages[] = Message::assistant(new ToolUseBlock($tool, $tool, []));
            $messages[] = Message::user(new ToolResultBlock($tool, 'success', [new TextBlock($tool)]));
        }
        $context = new ContextState($messages, new Agent(new AgentConfig(new TokenCountingModel())), 0.1);

        self::assertTrue(Offload::drop(['excluded', 'tool::included', '!tool::excluded'])->apply($context));

        self::assertSame($messages[1], $context->messages[1]);
        self::assertNotSame($messages[3], $context->messages[3]);
        self::assertSame($messages[5], $context->messages[5]);
        $this->expectException(\InvalidArgumentException::class);
        Offload::drop(['tool::excluded', '!excluded']);
    }

    public function testTypeScriptOverflowPresetNameUsesTheSameDropStrategy(): void
    {
        self::assertInstanceOf(DropStrategy::class, StrategyPresets::resolvePreset('overflowProtection')[0]);
    }
}
