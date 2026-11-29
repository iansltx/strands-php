<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\Offload;
use Strands\ContextManager\OffloadConditions;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\OffloadToolFilter;
use Strands\ContextManager\Stash;
use Strands\ContextManager\StashRefs;
use Strands\ContextManager\Strategies\BaseOffloadStrategy;
use Strands\ContextManager\Strategies\DropStrategy;
use Strands\ContextManager\Strategies\EmergencyTruncateStrategy;
use Strands\ContextManager\Strategies\SummarizeStrategy;
use Strands\ContextManager\Strategies\TruncateStrategy;
use Strands\ContextManager\SummarizeConfig;
use Strands\ContextManager\TruncateConfig;
use Strands\ContextManager\TruncatePreview;
use Strands\Conversation\MessagePinning;
use Strands\Hooks\HookRegistry;
use Strands\Hooks\MessageAddedEvent;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\ModelStreamEvent;
use Strands\Storage\InMemoryStorage;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\TokenCountingModel;

final class UpstreamContextOffloadStrategiesTest extends TestCase
{
    public function testStashRefsFormattingMatchesUpstream(): void
    {
        self::assertSame('', StashRefs::formatStashRefs([]));
        self::assertSame(' [ref: tu_1_0]', StashRefs::formatStashRefs(['tu_1_0']));
        self::assertSame(' [refs: msg-1_0, msg-1_1]', StashRefs::formatStashRefs(['msg-1_0', 'msg-1_1']));
        self::assertSame(' [refs: a, b, c]', StashRefs::formatStashRefs(['a', 'b', 'c']));
    }

    public function testDropReplacesBothTextTargetsWithoutThreshold(): void
    {
        $model = new TokenCountingModel();
        $m0 = new Message(Role::User, [new TextBlock('one')], null, 'u-1');
        $m1 = new Message(Role::Assistant, [new TextBlock('two')], null, 'a-1');
        $context = new ContextState([$m0, $m1], self::agent($model), 0.1);

        self::assertTrue(Offload::drop(OffloadTarget::UserText)->apply($context));
        self::assertTrue(Offload::drop(OffloadTarget::AssistantText)->apply($context));

        $first = $context->messages[0];
        self::assertSame(Role::User, $first->role);
        self::assertSame('u-1', $first->trackingId);
        self::assertSame('[Dropped: ~1 tokens]', $first->text());
        $second = $context->messages[1];
        self::assertSame(Role::Assistant, $second->role);
        self::assertSame('a-1', $second->trackingId);
        self::assertSame('[Dropped: ~1 tokens]', $second->text());
    }

    public function testDropReplacesToolResultsAndHonorsStatusTargets(): void
    {
        $agent = self::agent(new TokenCountingModel());
        [$useOne, $resultOne] = self::toolPair('lookup', 'tu-1', 'output one', 'success');
        [$useTwo, $resultTwo] = self::toolPair('compute', 'tu-2', 'output two', 'error');

        $successContext = new ContextState([$useOne, $resultOne], $agent, 0.1);
        self::assertTrue(Offload::drop(OffloadTarget::ToolResults)->apply($successContext));
        $dropped = $successContext->messages[1]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $dropped);
        self::assertSame('tu-1', $dropped->toolUseId);
        self::assertSame('success', $dropped->status);
        self::assertSame('[Dropped: ~1 tokens]', self::resultText($dropped));

        $errorContext = new ContextState([$useTwo, $resultTwo], $agent, 0.1);
        self::assertTrue(Offload::drop(OffloadTarget::ToolResultErrors)->apply($errorContext));
        $errorDropped = $errorContext->messages[1]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $errorDropped);
        self::assertSame('tu-2', $errorDropped->toolUseId);
        self::assertSame('error', $errorDropped->status);
        self::assertSame('[Dropped: ~1 tokens]', self::resultText($errorDropped));

        $untouched = $errorContext->messages[0]->content[0];
        self::assertInstanceOf(ToolUseBlock::class, $untouched);

        $wrongStatusContext = new ContextState([$useOne, $resultOne], $agent, 0.1);
        self::assertFalse(Offload::drop(OffloadTarget::ToolResultErrors)->apply($wrongStatusContext));
        self::assertSame($resultOne, $wrongStatusContext->messages[1], 'A success result is out of scope for errors.');
    }

    public function testDropMarkersCarryStashRefs(): void
    {
        $model = new TokenCountingModel();
        $msg = new Message(Role::User, [new TextBlock('big')], null, 'msg-1');
        $context = new ContextState(
            [$msg],
            self::agent($model),
            0.1,
            stash: new Stash(new InMemoryStorage(), 'session-1', 'agent-a'),
        );

        self::assertTrue(Offload::drop(OffloadTarget::UserText)->apply($context));
        self::assertSame('[Dropped: ~1 tokens] [ref: msg-1_0]', $context->messages[0]->text());
    }

    public function testDropThresholdGatesPerBlockOffloadAtTheBoundary(): void
    {
        $small = new TextBlock('small');
        $large = new TextBlock('large');
        $model = TokenCountingModel::perBlock([spl_object_id($small) => 100, spl_object_id($large) => 101]);
        $message = new Message(Role::User, [$small, $large], null, 'm-1');
        $context = new ContextState([$message], self::agent($model), 0.1);

        self::assertTrue(Offload::drop(OffloadTarget::UserText)->when(blockThreshold: 100)->apply($context));

        $content = $context->messages[0]->content;
        self::assertSame($small, $content[0], 'A block at exactly the threshold stays.');
        $dropped = $content[1];
        self::assertInstanceOf(TextBlock::class, $dropped);
        self::assertSame('[Dropped: ~101 tokens]', $dropped->text);
        self::assertSame('m-1', $context->messages[0]->trackingId);
    }

    public function testToolNameFiltersRouteToolResultsByResolvedToolName(): void
    {
        $agent = self::agent(new TokenCountingModel());
        [$useOne, $resultOne] = self::toolPair('lookup', 'tu-1', 'matched output');
        [$useTwo, $resultTwo] = self::toolPair('compute', 'tu-2', 'unmatched output');
        $included = new ContextState([$useOne, $resultOne, $useTwo, $resultTwo], $agent, 0.1);

        self::assertTrue(Offload::drop(OffloadToolFilter::parse(['tool::lookup']))->apply($included));
        $droppedIncluded = $included->messages[1]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $droppedIncluded);
        self::assertSame('[Dropped: ~1 tokens]', self::resultText($droppedIncluded));
        $keptIncluded = $included->messages[3]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $keptIncluded);
        self::assertSame('unmatched output', self::resultText($keptIncluded));

        [$useThree, $resultThree] = self::toolPair('lookup', 'tu-3', 'excluded output');
        [$useFour, $resultFour] = self::toolPair('compute', 'tu-4', 'included output');
        $excluded = new ContextState([$useThree, $resultThree, $useFour, $resultFour], $agent, 0.1);

        self::assertTrue(Offload::drop(OffloadToolFilter::parse(['!tool::lookup']))->apply($excluded));
        $keptExcluded = $excluded->messages[1]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $keptExcluded);
        self::assertSame('excluded output', self::resultText($keptExcluded));
        $droppedExcluded = $excluded->messages[3]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $droppedExcluded);
        self::assertSame('[Dropped: ~1 tokens]', self::resultText($droppedExcluded));
    }

    public function testMessageLevelUtilizationGateAndOverflowBypass(): void
    {
        $model = new TokenCountingModel();
        $agent = self::agent($model);
        $strategy = Offload::drop(OffloadTarget::Any)->when(utilization: 0.5);

        $below = new ContextState(
            [Message::user('head'), Message::assistant('middle'), Message::user('tail')],
            $agent,
            0.3,
        );
        self::assertFalse($strategy->apply($below));
        self::assertSame(['head', 'middle', 'tail'], self::texts($below->messages));

        $bypass = new ContextState(
            [Message::user('head'), Message::assistant('middle'), Message::user('tail')],
            $agent,
            0.1,
            overflow: true,
        );
        self::assertTrue($strategy->apply($bypass));
        self::assertSame(['head', '[Dropped: earlier messages, ~1 tokens]', 'tail'], self::texts($bypass->messages));
        self::assertSame(Role::Assistant, $bypass->messages[1]->role);
    }

    public function testMessageLevelThresholdUsesTheSumOfTheBlocks(): void
    {
        $model = new TokenCountingModel(static fn (ContentBlock $block): int => str_starts_with(
            $block instanceof TextBlock ? $block->text : '',
            'big',
        ) ? 600 : 10);
        $agent = self::agent($model);
        $strategy = Offload::drop(OffloadTarget::Any)->when(threshold: 1000, utilization: 0.5);

        $belowMessages = [
            Message::user('small one'),
            new Message(Role::Assistant, [new TextBlock('big one'), new TextBlock('big again')]),
            Message::user('small two'),
            new Message(Role::Assistant, [new TextBlock('big two')]),
        ];
        $below = new ContextState($belowMessages, $agent, 0.4);
        self::assertFalse($strategy->apply($below));
        self::assertSame($belowMessages, $below->messages);

        $context = new ContextState(
            [
                Message::user('small one'),
                new Message(Role::Assistant, [new TextBlock('big one'), new TextBlock('big again')]),
                Message::user('small two'),
                new Message(Role::Assistant, [new TextBlock('big two')]),
            ],
            $agent,
            0.6,
        );
        self::assertTrue($strategy->apply($context));
        self::assertSame(
            ['small one', '[Dropped: earlier messages, ~1,200 tokens]', 'small two', 'big two'],
            self::texts($context->messages),
            'Only oversized non-boundary messages are removed.',
        );
    }

    public function testToolResultPairSafeRemovalExpandsToPartners(): void
    {
        $model = new TokenCountingModel();
        [$useOne, $resultOne] = self::toolPair('lookup', 'tu-1', 'result body');
        $context = new ContextState(
            [
                Message::user('head'),
                $useOne,
                $resultOne,
                Message::assistant('middle'),
                Message::user('tail'),
            ],
            self::agent($model),
            0.1,
            overflow: true,
        );

        self::assertTrue(Offload::drop(OffloadTarget::Any)->when(utilization: 0.5)->apply($context));

        self::assertSame(['head', '[Dropped: earlier messages, ~3 tokens]', 'tail'], self::texts($context->messages));
        self::assertSame(Role::Assistant, $context->messages[1]->role);
    }

    public function testToolResultRemovalProtectsTheHeadToolUsePartner(): void
    {
        $model = new TokenCountingModel();
        [$useOne, $resultOne] = self::toolPair('lookup', 'tu-1', 'result body');
        $messages = [$useOne, $resultOne, Message::assistant('after')];
        $context = new ContextState($messages, self::agent($model), 0.1, overflow: true);

        self::assertFalse(Offload::drop(OffloadTarget::Any)->when(utilization: 0.5)->apply($context));
        self::assertSame($messages, $context->messages, 'Neither the head pair nor the last message is removable.');
    }

    public function testSpliceWithPairsReturnsRemovedCountAndLowestIndex(): void
    {
        [$useOne, $resultOne] = self::toolPair('lookup', 'tu-1', 'out');
        $m0 = Message::user('head');
        $m3 = Message::assistant('tail');
        $messages = [$m0, $useOne, $resultOne, $m3];

        [$removed, $lowestIndex] = BaseOffloadStrategy::spliceWithPairs($messages, [$resultOne]);

        self::assertSame(2, $removed, 'The tool result pulls in its tool-use partner.');
        self::assertSame(1, $lowestIndex);
        self::assertSame([$m0, $m3], $messages);
    }

    public function testCollectRemovableWithPairProtectsTheHead(): void
    {
        $useOne = Message::assistant(new ToolUseBlock('lookup', 'tu-1', []));
        $resultOne = Message::user(new ToolResultBlock('tu-1', 'success', [new TextBlock('out')]));
        $after = Message::assistant('after');
        $messages = [$useOne, $resultOne, $after];

        self::assertSame([], BaseOffloadStrategy::collectRemovableWithPair($messages, 1));
        self::assertSame([], BaseOffloadStrategy::collectRemovableWithPair($messages, 0));
        self::assertSame([], BaseOffloadStrategy::collectRemovableWithPair($messages, 2));
        $lead = Message::user('lead');
        self::assertSame(
            [$resultOne, $useOne],
            BaseOffloadStrategy::collectRemovableWithPair([$lead, $useOne, $resultOne, $after], 2),
        );
        self::assertSame(
            [],
            BaseOffloadStrategy::collectRemovableWithPair([$useOne, $resultOne], 1),
            'The head tool use cannot join its result pair.',
        );
    }

    public function testRepairAlternationMergesRunsAndPreservesPinsAndTrackingIds(): void
    {
        $messages = [
            new Message(Role::User, [new TextBlock('a')], null, 'u-1'),
            new Message(Role::User, [new TextBlock('b')], null, 'u-2'),
            Message::assistant('c'),
        ];
        BaseOffloadStrategy::repairAlternation($messages);

        self::assertCount(2, $messages);
        $merged = $messages[0];
        self::assertSame(Role::User, $merged->role);
        self::assertSame('u-1', $merged->trackingId, 'The previous tracking id is kept.');
        self::assertNull($merged->metadata, 'Metadata is dropped unless a merge side was pinned.');
        self::assertSame('ab', $merged->text());
        self::assertSame('c', $messages[1]->text());

        $pinnedMessages = MessagePinning::pin([
            new Message(Role::User, [new TextBlock('a')], null, 'u-1'),
            new Message(Role::User, [new TextBlock('b')], null, 'u-2'),
            Message::assistant('c'),
        ], 1);
        BaseOffloadStrategy::repairAlternation($pinnedMessages);

        self::assertCount(2, $pinnedMessages);
        self::assertTrue(MessagePinning::hasPinnedFlag($pinnedMessages[0]));
        self::assertSame(['custom' => ['pinned' => true]], $pinnedMessages[0]->metadata);
        self::assertSame('ab', $pinnedMessages[0]->text());
    }

    public function testPinnedMessagesAreNeverOffloadedPerBlock(): void
    {
        $model = new TokenCountingModel();
        $pinned = MessagePinning::pin([
            Message::user('alpha'),
            new Message(Role::User, [new TextBlock('beta')]),
            Message::user('gamma'),
        ], 1);
        $pinnedMessage = $pinned[1];
        $context = new ContextState($pinned, self::agent($model), 0.1);

        self::assertTrue(Offload::drop(OffloadTarget::UserText)->apply($context));
        self::assertSame($pinnedMessage, $context->messages[1]);
        self::assertSame('beta', $context->messages[1]->text());
        self::assertSame('[Dropped: ~1 tokens]', $context->messages[0]->text());
        self::assertSame('[Dropped: ~1 tokens]', $context->messages[2]->text());
    }

    public function testPinnedToolUseProtectsItsResultPartnerFromPerBlockOffload(): void
    {
        $model = new TokenCountingModel();
        $pinned = MessagePinning::pin(
            self::toolPair('lookup', 'tu-1', 'result body'),
            0,
        );
        $context = new ContextState($pinned, self::agent($model), 0.1);

        self::assertFalse(Offload::drop(OffloadTarget::ToolResults)->apply($context));
        self::assertSame($pinned[1], $context->messages[1]);
        $toolResult = $context->messages[1]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $toolResult);
        self::assertSame('result body', self::resultText($toolResult));
    }

    public function testPreserveRecentCountKeepsTheMostRecentMatchingMessages(): void
    {
        $model = new TokenCountingModel();
        $head = Message::user('task');
        $keep = new ToolResultBlock('tu-3', 'success', [new TextBlock('result three')]);
        $context = new ContextState(
            [
                $head,
                Message::user(new ToolResultBlock('tu-1', 'success', [new TextBlock('result one')])),
                Message::user(new ToolResultBlock('tu-2', 'success', [new TextBlock('result two')])),
                Message::user($keep),
                Message::assistant('notes'),
            ],
            self::agent($model),
            0.1,
        );

        self::assertTrue(Offload::drop(OffloadTarget::ToolResults)->when(preserveRecent: 1)->apply($context));

        self::assertSame($head, $context->messages[0]);
        $droppedOne = $context->messages[1]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $droppedOne);
        self::assertSame('[Dropped: ~1 tokens]', self::resultText($droppedOne));
        $droppedTwo = $context->messages[2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $droppedTwo);
        self::assertSame('[Dropped: ~1 tokens]', self::resultText($droppedTwo));
        self::assertSame($keep, $context->messages[3]->content[0], 'The most recent match is preserved.');
        self::assertSame('notes', $context->messages[4]->text());
    }

    public function testPreserveRecentRatioKeepsACeiledShareOfMatches(): void
    {
        $model = new TokenCountingModel();
        $head = Message::user('task');
        $keptOne = new ToolResultBlock('tu-3', 'success', [new TextBlock('result three')]);
        $keptTwo = new ToolResultBlock('tu-4', 'success', [new TextBlock('result four')]);
        $context = new ContextState(
            [
                $head,
                Message::user(new ToolResultBlock('tu-1', 'success', [new TextBlock('result one')])),
                Message::user(new ToolResultBlock('tu-2', 'success', [new TextBlock('result two')])),
                Message::user($keptOne),
                Message::user($keptTwo),
            ],
            self::agent($model),
            0.1,
        );

        self::assertTrue(Offload::drop(OffloadTarget::ToolResults)->when(preserveRecent: '50%')->apply($context));
        self::assertSame($head, $context->messages[0]);
        $droppedOne = $context->messages[1]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $droppedOne);
        self::assertSame('[Dropped: ~1 tokens]', self::resultText($droppedOne));
        $droppedTwo = $context->messages[2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $droppedTwo);
        self::assertSame('[Dropped: ~1 tokens]', self::resultText($droppedTwo));
        self::assertSame($keptOne, $context->messages[3]->content[0]);
        self::assertSame($keptTwo, $context->messages[4]->content[0]);

        $ratioCoversAll = [
            Message::user(new ToolResultBlock('tu-1', 'success', [new TextBlock('a')])),
            Message::user(new ToolResultBlock('tu-2', 'success', [new TextBlock('b')])),
            Message::user(new ToolResultBlock('tu-3', 'success', [new TextBlock('c')])),
        ];
        $untouched = new ContextState($ratioCoversAll, self::agent($model), 0.1);
        self::assertFalse(
            Offload::drop(OffloadTarget::ToolResults)->when(preserveRecent: '70%')->apply($untouched),
            'ceil(3 * 0.7) = 3 preserves every match, so nothing is offloaded.',
        );
        self::assertSame($ratioCoversAll, $untouched->messages);
    }

    public function testTruncateReplacesToolResultsTextAndMedia(): void
    {
        $config = new TruncateConfig(previewTokens: 100, preview: TruncatePreview::Tail);
        $counter = static fn (ContentBlock $block): int => match (true) {
            $block instanceof ImageBlock => 4000,
            default => 3000,
        };
        $toolResult = new ToolResultBlock('tu-1', 'success', [new TextBlock(str_repeat('x', 5000))]);
        $image = new ImageBlock('png', ['bytes' => 'raw-bytes']);
        $text = new TextBlock(str_repeat('y', 5000));
        $message = new Message(Role::User, [$image, $toolResult, $text], null, 'm-1');
        $context = new ContextState(
            [Message::user('task'), $message, Message::assistant('latest')],
            self::agent(new TokenCountingModel($counter)),
            0.1,
        );

        self::assertTrue(Offload::truncate(OffloadTarget::UserText, $config)->apply($context));
        self::assertTrue(Offload::truncate(OffloadTarget::ToolResults, $config)->apply($context));
        self::assertTrue(Offload::truncate(OffloadTarget::Media, $config)->when(contextUtilization: '10%')->apply($context));

        $replaced = $context->messages[1];
        self::assertNotSame($message, $replaced);
        self::assertSame('m-1', $replaced->trackingId);
        self::assertSame(Role::User, $replaced->role);
        $content = $replaced->content;
        $media = $content[0];
        self::assertInstanceOf(TextBlock::class, $media);
        self::assertSame('[Offloaded: image, ~4,000 tokens, removed from context after it was received]', $media->text);
        $truncatedResult = $content[1];
        self::assertInstanceOf(ToolResultBlock::class, $truncatedResult);
        self::assertSame('tu-1', $truncatedResult->toolUseId);
        self::assertSame('success', $truncatedResult->status);
        $preview = $truncatedResult->content[0];
        self::assertInstanceOf(TextBlock::class, $preview);
        self::assertStringStartsWith('[Truncated: 1 block, ~', $preview->text);
        self::assertStringEndsWith(str_repeat('x', 400), $preview->text, 'Tail preview keeps the end.');
        $truncatedText = $content[2];
        self::assertInstanceOf(TextBlock::class, $truncatedText);
        self::assertStringStartsWith('[Truncated: 1 block, ~', $truncatedText->text);
    }

    public function testTruncateKeepsBlocksThatAreNotActuallyShrunk(): void
    {
        $toolResult = new ToolResultBlock('tu-1', 'success', [new TextBlock('tiny')]);
        $text = new TextBlock('tiny');
        $message = new Message(Role::User, [$toolResult, $text], null, 'm-1');
        $context = new ContextState(
            [$message],
            self::agent(new TokenCountingModel(static fn (): int => 5000)),
            0.1,
        );

        self::assertFalse(Offload::truncate(OffloadTarget::UserText)->apply($context));
        self::assertFalse(Offload::truncate(OffloadTarget::ToolResults)->apply($context));
        self::assertSame($message, $context->messages[0], 'Nothing changed, so no message was replaced.');
    }

    public function testTruncateAppendsStashRefsToPreviews(): void
    {
        $stash = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');
        $model = new TokenCountingModel(static fn (): int => 2000);
        $message = new Message(Role::User, [new TextBlock(str_repeat('x', 8000))], null, 'msg-1');
        $context = new ContextState([$message], self::agent($model), 0.1, stash: $stash);

        self::assertTrue(Offload::truncate(OffloadTarget::UserText)->apply($context));

        $text = $context->messages[0]->content[0];
        self::assertInstanceOf(TextBlock::class, $text);
        self::assertStringStartsWith('[Truncated: 1 block, ~', $text->text);
        self::assertStringEndsWith(" [ref: msg-1_0]", $text->text);

        $resultOne = new ToolResultBlock('tu-1', 'success', [
            new TextBlock(str_repeat('a', 5000)),
            new TextBlock(str_repeat('b', 5000)),
        ]);
        $messageTwo = new Message(Role::User, [$resultOne], null, 'msg-2');
        $contextTwo = new ContextState([$messageTwo], self::agent($model), 0.1, stash: $stash);
        self::assertTrue(Offload::truncate(OffloadTarget::ToolResults)->apply($contextTwo));

        $truncated = $contextTwo->messages[0]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $truncated);
        self::assertSame('tu-1', $truncated->toolUseId);
        $preview = $truncated->content[0];
        self::assertInstanceOf(TextBlock::class, $preview);
        self::assertStringEndsWith(" [ref: tu-1]", $preview->text);
    }

    public function testTruncateThresholdMustExceedPreviewTokens(): void
    {
        try {
            new TruncateStrategy(
                OffloadTarget::ToolResults,
                new TruncateConfig(previewTokens: 1000),
                new OffloadConditions(threshold: 1000),
            );
            self::fail('threshold <= previewTokens must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                'threshold (1000) must be greater than preview_tokens (1000) to ensure truncation converges',
                $exception->getMessage(),
            );
        }

        try {
            Offload::truncate(OffloadTarget::ToolResults)->when(threshold: 500);
            self::fail('The when() builder validates the rebuilt conditions too.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                'threshold (500) must be greater than preview_tokens (1000) to ensure truncation converges',
                $exception->getMessage(),
            );
        }

        $valid = new TruncateStrategy(
            OffloadTarget::ToolResults,
            new TruncateConfig(previewTokens: 1000),
            new OffloadConditions(threshold: 1001),
        );
        self::assertSame('offload:truncate', $valid->name());
    }

    public function testRetrievalToolResultsAreNeverOffloadedWhenTheStashIsPresent(): void
    {
        $stash = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');
        $model = new TokenCountingModel(static fn (): int => 5000);
        [$useRetrieval, $resultRetrieval] = self::toolPair('retrieve_context', 'tu-1', 'huge retrieval output');
        [$useLookup, $resultLookup] = self::toolPair('lookup', 'tu-2', 'huge lookup output');

        $withStash = new ContextState(
            [$useRetrieval, $resultRetrieval, $useLookup, $resultLookup],
            self::agent($model),
            0.1,
            stash: $stash,
        );
        self::assertTrue(Offload::drop(OffloadTarget::ToolResults)->when(blockThreshold: 100)->apply($withStash));
        $keptResult = $withStash->messages[1]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $keptResult);
        self::assertSame('huge retrieval output', self::resultText($keptResult));
        $droppedLookup = $withStash->messages[3]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $droppedLookup);
        self::assertSame('[Dropped: ~5,000 tokens] [ref: tu-2]', self::resultText($droppedLookup));

        $withoutStash = new ContextState([$useRetrieval, $resultRetrieval], self::agent($model), 0.1);
        self::assertTrue(Offload::drop(OffloadTarget::ToolResults)->when(blockThreshold: 100)->apply($withoutStash));
        $droppedRetrieval = $withoutStash->messages[1]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $droppedRetrieval);
        self::assertSame('[Dropped: ~5,000 tokens]', self::resultText($droppedRetrieval));
    }

    public function testEmergencyTruncateOnlyFiresAtFullUtilizationOrOverflow(): void
    {
        $strategy = new EmergencyTruncateStrategy();
        $messages = self::alternating(['m0', 'm1', 'm2', 'm3']);
        $context = new ContextState($messages, self::agent(new TokenCountingModel(null, [], 100)), 0.1);

        self::assertFalse($strategy->apply($context), '4 tokens / limit 100 stay below the 1.0 gate.');
        self::assertSame($messages, $context->messages);

        $atLimit = new ContextState(
            self::alternating(['m0', 'm1', 'm2', 'm3']),
            self::agent(new TokenCountingModel(null, [], 4)),
            0.9,
        );
        self::assertTrue($strategy->apply($atLimit), 'Recomputed utilization of exactly 1.0 fires.');
        self::assertSame(['m0', 'm3[... earlier messages elided, ~2 tokens ...]'], self::texts($atLimit->messages));

        $tiny = new ContextState(
            self::alternating(['m0', 'm1', 'm2']),
            self::agent(new TokenCountingModel(null, [], 4)),
            0.9,
            overflow: true,
        );
        self::assertFalse($strategy->apply($tiny), 'Emergency truncation needs more than 3 messages.');
    }

    public function testEmergencyTruncateCutsAtAnAssistantBoundaryIgnoringPins(): void
    {
        $agent = self::agent(new TokenCountingModel(null, [], 100));
        $pinned = MessagePinning::pin(self::alternating(['m0', 'm1', 'm2', 'm3', 'm4', 'm5']), 1);
        $context = new ContextState($pinned, $agent, 0.0, overflow: true);

        self::assertTrue((new EmergencyTruncateStrategy())->apply($context));

        self::assertCount(4, $context->messages, 'The 20% cut advances to an assistant boundary and includes a marker.');
        self::assertSame(['m0', 'm3[... earlier messages elided, ~2 tokens ...]', 'm4', 'm5'], self::texts($context->messages));
    }

    public function testEmergencyTruncateRegistersNoEagerHooks(): void
    {
        $keep = new Message(Role::User, [new TextBlock('lead')], null, 'keep-1');
        $big = new Message(Role::Assistant, [new TextBlock(str_repeat('x', 250))], null, 'big-1');
        $agent = new Agent(new AgentConfig(new TokenCountingModel(), messages: [$keep, $big]));
        (new EmergencyTruncateStrategy())->init($agent, null);

        self::dispatchMessageAdded($agent, $big);

        self::assertSame([$keep, $big], $agent->messages(), 'init() only stores the stash; no eager hook ran.');
    }

    public function testSummarizeBatchesEligibleMessagesIntoOneSummaryMessage(): void
    {
        $model = new TokenCountingModel(static fn (): int => 5, [Events::text('SUMMARY BODY')]);
        $agent = self::agent($model);
        $strategy = Offload::summarize(OffloadTarget::Any)->when(utilization: 0.5);

        $belowMessages = [
            Message::user('head'),
            new Message(Role::Assistant, [new TextBlock('reply')]),
            Message::user('tail'),
        ];
        $below = new ContextState($belowMessages, $agent, 0.4);
        self::assertFalse($strategy->apply($below));
        self::assertSame($belowMessages, $below->messages);

        $context = new ContextState(
            [
                Message::user('head'),
                new Message(Role::Assistant, [new TextBlock('reply')]),
                Message::user('tail'),
            ],
            $agent,
            0.6,
        );
        self::assertTrue($strategy->apply($context));
        self::assertSame(
            ['head', "[Summarized: earlier messages, ~5 tokens]\n\nSUMMARY BODY", 'tail'],
            self::texts($context->messages),
        );
        self::assertSame(Role::Assistant, $context->messages[1]->role);
    }

    public function testSummarizeIsANoOpWhenTheSummarizerYieldsNothing(): void
    {
        $model = new TokenCountingModel(static fn (): int => 5, [[]]);
        $messages = [
            Message::user('head'),
            new Message(Role::Assistant, [new TextBlock('reply')]),
            Message::user('tail'),
        ];
        $context = new ContextState($messages, self::agent($model), 0.6, overflow: true);

        self::assertFalse(Offload::summarize(OffloadTarget::Any)->when(utilization: 0.5)->apply($context));
        self::assertSame($messages, $context->messages);
    }

    public function testSummarizeReplacesBlocksAndFallsBackToOffloadedMarkers(): void
    {
        $counter = static fn (ContentBlock $block): int => match (true) {
            $block instanceof ToolResultBlock => 5000,
            $block instanceof ImageBlock => 400,
            $block instanceof DocumentBlock => 150,
            default => 3000,
        };
        $scripts = [
            [],
            Events::text('T-SUMMARY'),
            [],
            Events::text('D-SUMMARY'),
            Events::text('R-SUMMARY'),
        ];
        $agent = self::agent(new TokenCountingModel($counter, $scripts));
        $strategy = Offload::summarize(OffloadTarget::UserText);

        $noSummary = new ContextState(
            [new Message(Role::User, [new TextBlock(str_repeat('x', 4000))])],
            $agent,
            0.1,
        );
        self::assertFalse($strategy->apply($noSummary));
        self::assertSame(
            str_repeat('x', 4000),
            self::textOf($noSummary->messages[0], 0),
            'A failed summarization call returns null and the block stays.',
        );

        $context = new ContextState(
            [
                Message::user('task'),
                new Message(Role::User, [
                    new TextBlock(str_repeat('x', 4000)),
                    new ImageBlock('png', ['bytes' => 'raw-bytes']),
                    new DocumentBlock('notes', 'txt', ['text' => 'source']),
                ]),
                Message::user(new ToolResultBlock('tu-1', 'success', [
                    new TextBlock('result body'),
                    new JsonBlock(['key' => 'value']),
                ])),
            ],
            $agent,
            0.1,
        );
        self::assertTrue($strategy->when(contextUtilization: '10%')->apply($context));
        self::assertTrue(Offload::summarize(OffloadTarget::Media)->when(contextUtilization: '10%')->apply($context));
        self::assertTrue(Offload::summarize(OffloadTarget::ToolResults)->apply($context));

        $summaryMessage = $context->messages[1];
        self::assertSame(
            "[Summarized: text block, ~3,000 tokens]\n\nT-SUMMARY",
            self::textOf($summaryMessage, 0),
        );
        self::assertSame('[Offloaded: image, ~400 tokens, removed from context after it was received]', self::textOf($summaryMessage, 1));
        self::assertSame(
            "[Summarized: document, ~150 tokens]\n\nD-SUMMARY",
            self::textOf($summaryMessage, 2),
        );
        $summarizedResult = $context->messages[2]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $summarizedResult);
        self::assertSame('tu-1', $summarizedResult->toolUseId);
        self::assertSame('success', $summarizedResult->status);
        self::assertSame(
            "[Summarized: tool result, ~5,000 tokens]\n\nR-SUMMARY",
            self::resultText($summarizedResult),
        );
    }

    public function testOffloadFactoryReturnsStrategiesWithNamesAndConfigs(): void
    {
        $drop = Offload::drop(OffloadTarget::ToolResults);
        self::assertInstanceOf(DropStrategy::class, $drop);
        self::assertSame('offload:drop', $drop->name());
        self::assertSame(OffloadTarget::ToolResults, $drop->target());

        $truncate = Offload::truncate(OffloadTarget::Any, new TruncateConfig(previewTokens: 750));
        self::assertInstanceOf(TruncateStrategy::class, $truncate);
        self::assertSame('offload:truncate', $truncate->name());
        self::assertSame(750, $truncate->config()->previewTokens);

        $summarize = Offload::summarize(OffloadTarget::AssistantText, new SummarizeConfig(systemPrompt: 'be terse'));
        self::assertInstanceOf(SummarizeStrategy::class, $summarize);
        self::assertSame('offload:summarize', $summarize->name());
        self::assertSame('be terse', $summarize->config()->systemPrompt);
    }

    public function testWhenRebuildsConditionsAndLeavesTheOriginalUntouched(): void
    {
        $base = Offload::drop(OffloadTarget::AssistantText);
        self::assertNull($base->threshold());
        self::assertNull($base->utilizationThreshold());
        self::assertSame(0.0, $base->preserveRecent());

        $derived = $base->when(threshold: 500, utilization: 0.85, preserveRecent: 3);
        self::assertNotSame($base, $derived);
        self::assertInstanceOf(DropStrategy::class, $derived);
        self::assertSame(OffloadTarget::AssistantText, $derived->target());
        self::assertSame(500, $derived->threshold());
        self::assertSame(0.85, $derived->utilizationThreshold());
        self::assertSame(3.0, $derived->preserveRecent());

        self::assertNull($base->threshold(), 'when() returns a new instance.');

        $ratio = $base->when(utilization: 0.7, preserveRecent: 0.7);
        self::assertNull($ratio->threshold());
        self::assertSame(0.7, $ratio->utilizationThreshold());
        self::assertSame(0.7, $ratio->preserveRecent());

        $defaults = $base->when();
        self::assertNull($defaults->threshold());
        self::assertNull($defaults->utilizationThreshold());
        self::assertSame(0.0, $defaults->preserveRecent(), 'preserveRecent 0/null is omitted.');

        $clamped = $base->when(threshold: -5, utilization: -0.5, preserveRecent: -2);
        self::assertSame(0, $clamped->threshold(), 'Negatives clamp to 0 at the strategy site.');
        self::assertSame(0.0, $clamped->utilizationThreshold());
        self::assertSame(0.0, $clamped->preserveRecent());

        $carryConfig = Offload::summarize(OffloadTarget::Any, new SummarizeConfig(systemPrompt: 'be terse'))
            ->when(threshold: 1500);
        self::assertSame('be terse', $carryConfig->config()->systemPrompt, 'when() carries the method config.');

        $truncateCarry = Offload::truncate(OffloadTarget::ToolResults, new TruncateConfig(previewTokens: 750))
            ->when(threshold: 1500);
        self::assertSame(750, $truncateCarry->config()->previewTokens);
    }

    public function testEagerHookOffloadsAnOversizedAddedMessageAndPreservesIdentity(): void
    {
        $counter = static fn (ContentBlock $block): int => $block instanceof TextBlock && strlen($block->text) > 100
            ? 5000
            : 1;
        $keep = new Message(Role::User, [new TextBlock('lead')], null, 'keep-1');
        $big = new Message(Role::Assistant, [new TextBlock(str_repeat('x', 250))], null, 'big-1');
        $agent = new Agent(new AgentConfig(new TokenCountingModel($counter), messages: [$keep, $big]));

        Offload::drop(OffloadTarget::AssistantText)->when(blockThreshold: 100)->init($agent, null);

        self::dispatchMessageAdded($agent, $big);

        $messages = $agent->messages();
        self::assertSame($keep, $messages[0], 'Unrelated messages keep their identity.');
        $replaced = $messages[1];
        self::assertNotSame($big, $replaced);
        self::assertSame('big-1', $replaced->trackingId, 'The replacement carries the original tracking id.');
        self::assertSame('[Dropped: ~5,000 tokens]', $replaced->text());
    }

    public function testEagerHookSkipsPinnedMessages(): void
    {
        $pinned = MessagePinning::pin([new Message(Role::User, [new TextBlock('huge pinned')], null, 'pin-1')], 0);
        $keep = new Message(Role::Assistant, [new TextBlock('lead')], null, 'lead-1');
        $agent = new Agent(new AgentConfig(new TokenCountingModel(static fn (): int => 5000), messages: [$keep, $pinned[0]]));

        Offload::drop(OffloadTarget::UserText)->when(blockThreshold: 100)->init($agent, null);

        self::dispatchMessageAdded($agent, $pinned[0]);

        self::assertSame([$keep, $pinned[0]], $agent->messages());
    }

    public function testEagerHookIsNotRegisteredForMessageLevelOrPreserveRecentStrategies(): void
    {
        $counter = static fn (): int => 5000;
        $keep = new Message(Role::User, [new TextBlock('lead')], null, 'keep-1');
        $big = new Message(Role::Assistant, [new TextBlock(str_repeat('x', 250))], null, 'big-1');
        $messageLevel = new Agent(new AgentConfig(new TokenCountingModel($counter), messages: [$keep, $big]));
        $preserveRecent = new Agent(new AgentConfig(new TokenCountingModel($counter), messages: [$keep, $big]));

        Offload::drop(OffloadTarget::Any)->when(utilization: 0.5)->init($messageLevel, null);
        Offload::drop(OffloadTarget::AssistantText)->when(preserveRecent: 1)->init($preserveRecent, null);

        self::dispatchMessageAdded($messageLevel, $big);
        self::dispatchMessageAdded($preserveRecent, $big);

        self::assertSame([$keep, $big], $messageLevel->messages());
        self::assertSame([$keep, $big], $preserveRecent->messages());
    }

    public function testEagerHookRunsThroughTheRealAgentLoopBeforeTheModelCall(): void
    {
        $counter = static fn (ContentBlock $block): int => $block instanceof TextBlock && strlen($block->text) > 100
            ? 5000
            : 1;
        $model = new TokenCountingModel($counter, [Events::text('done')], 10_000);
        $agent = new Agent(new AgentConfig($model));

        Offload::drop(OffloadTarget::UserText)->when(blockThreshold: 100)->init($agent, null);

        $result = $agent->invoke(str_repeat('huge ', 50));

        $messages = $result->messages;
        self::assertCount(2, $messages);
        self::assertSame('[Dropped: ~5,000 tokens]', $messages[0]->text(), 'The added message was offloaded eagerly.');
        self::assertSame(Role::Assistant, $messages[1]->role);
        self::assertSame('done', $messages[1]->text());
    }

    public function testBuildToolNameMapOnlyMapsAssistantToolUses(): void
    {
        $messages = [
            self::toolPair('lookup', 'tu-1', 'out')[0],
            self::toolPair('compute', 'tu-2', 'out')[0],
            Message::user('plain'),
        ];

        self::assertSame(
            ['tu-1' => 'lookup', 'tu-2' => 'compute'],
            BaseOffloadStrategy::buildToolNameMap($messages),
        );
    }

    private static function agent(TokenCountingModel $model): Agent
    {
        return new Agent(new AgentConfig($model));
    }

    /**
     * @return array{0: Message, 1: Message}
     */
    private static function toolPair(string $toolName, string $toolUseId, string $output, string $status = 'success'): array
    {
        return [
            Message::assistant(new ToolUseBlock($toolName, $toolUseId, [])),
            Message::user(new ToolResultBlock($toolUseId, $status, [new TextBlock($output)])),
        ];
    }

    /**
     * @param list<string> $texts
     * @return list<Message>
     */
    private static function alternating(array $texts): array
    {
        $messages = [];
        foreach ($texts as $index => $text) {
            $role = $index % 2 === 0 ? Role::User : Role::Assistant;
            $messages[] = new Message($role, [new TextBlock($text)], null, 'm-' . $index);
        }

        return $messages;
    }

    /**
     * @param list<Message> $messages
     * @return list<string>
     */
    private static function texts(array $messages): array
    {
        $out = [];
        foreach ($messages as $message) {
            $out[] = $message->text();
        }

        return $out;
    }

    private static function textOf(Message $message, int $index): string
    {
        $block = $message->content[$index] ?? null;
        self::assertInstanceOf(TextBlock::class, $block);

        return $block->text;
    }

    private static function resultText(ToolResultBlock $block): string
    {
        $sub = $block->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $sub);

        return $sub->text;
    }

    private static function dispatchMessageAdded(Agent $agent, Message $message): void
    {
        $reflection = new ReflectionProperty(Agent::class, 'hooks');
        $hooks = $reflection->getValue($agent);
        self::assertInstanceOf(HookRegistry::class, $hooks);
        $hooks->dispatch(new MessageAddedEvent($agent, $message));
    }
}
