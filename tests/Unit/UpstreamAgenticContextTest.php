<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\ContextManager\Agentic\AgenticContextTools;
use Strands\ContextManager\Agentic\ContextCompression;
use Strands\ContextManager\Agentic\ContextStatusInjection;
use Strands\ContextManager\Agentic\MessageType;
use Strands\Conversation\MessagePinning;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Messages\CitationsBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\TokenCountingModel;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;

/**
 * Deterministic port tests for the agentic context-management mode: the
 * summarize_context / truncate_context / pin_context tools, the shared
 * compression helpers, and the live token-status injection middleware.
 */
final class UpstreamAgenticContextTest extends TestCase
{
    public function testSummarizeContextCompressesOldestMessagesWithExactResult(): void
    {
        $agent = $this->agent(15);
        $before = $agent->messages();
        $model = $agent->model();
        self::assertInstanceOf(AgenticScriptedModel::class, $model);

        $result = $this->runTool($agent, AgenticContextTools::summarizeContext(), []);

        self::assertSame('success', $result->status);
        self::assertSame(
            'Summarized 3 message(s). Removed 2 message(s), 13 remaining.',
            $this->resultText($result),
        );

        $after = $agent->messages();
        self::assertCount(13, $after);
        // The first user message is preserved verbatim, then the summary, then the tail.
        self::assertSame($before[0], $after[0]);
        self::assertSame(Role::User, $after[1]->role);
        self::assertSame('Discussion summary.', $this->messageText($after[1]));
        self::assertNotNull($after[1]->trackingId);
        self::assertSame($before[4], $after[2]);
        self::assertSame($before[14], $after[12]);

        // Summarization asked the model for a summary of only the eligible messages.
        self::assertCount(4, $model->inputs[0]);
        self::assertSame('Please summarize this conversation.', $this->messageText($model->inputs[0][3]));
        self::assertSame(
            ContextCompression::DEFAULT_SUMMARIZATION_PROMPT,
            $model->options[0]?->systemPrompt,
        );
    }

    public function testSummarizeContextPreservesFirstUserAndPinnedWithToolsFilter(): void
    {
        $messages = [
            Message::user('greeting'),
            Message::user('constraints'),
            Message::assistant([new ToolUseBlock('lookup', 't1', [])]),
            Message::user([new ToolResultBlock('t1', 'success', [new TextBlock('result one')])]),
            ...$this->textMessages(11),
        ];
        $agent = $this->agentWithMessages(MessagePinning::pin($messages, 1));
        $before = $agent->messages();
        self::assertTrue(MessagePinning::hasPinnedFlag($before[1]));

        $result = $this->runTool($agent, AgenticContextTools::summarizeContext(), [
            'message_type' => 'tools',
        ]);

        self::assertSame(
            'Summarized 2 "tools" message(s). Removed 1 message(s), 14 remaining.',
            $this->resultText($result),
        );

        $after = $agent->messages();
        self::assertCount(14, $after);
        self::assertSame($before[0], $after[0]);
        self::assertSame($before[1], $after[1]);
        self::assertTrue(MessagePinning::hasPinnedFlag($after[1]));
        self::assertSame(Role::User, $after[2]->role);
        self::assertSame('Discussion summary.', $this->messageText($after[2]));
        self::assertSame($before[4], $after[3]);
    }

    public function testSummarizeContextReportsNotEnoughEligibleMessages(): void
    {
        $agent = $this->agent(12);

        $result = $this->runTool($agent, AgenticContextTools::summarizeContext(), [
            'keep_recent' => 15,
        ]);

        self::assertSame(
            'No summarization performed: not enough eligible messages to compress '
            . '(conversation has 12 messages, preserving recent 15).',
            $this->resultText($result),
        );
        self::assertCount(12, $agent->messages());
    }

    public function testSummarizeContextReportsNoValidSplitBoundary(): void
    {
        $messages = [Message::user('u0'), Message::assistant('a1'), Message::user('u2')];
        for ($i = 3; $i < 13; $i++) {
            $messages[] = Message::assistant([new ToolUseBlock('lookup', "t$i", [])]);
        }
        $agent = $this->agentWithMessages($messages);
        $before = $agent->messages();

        $result = $this->runTool($agent, AgenticContextTools::summarizeContext(), []);

        self::assertSame(
            'No summarization performed: no valid split boundary found from index 3 onward '
            . "(requires a message that isn't mid-tool-call). Try a smaller keep_recent, a larger "
            . 'summary_ratio, or use truncate_context with message_type="tools" instead.',
            $this->resultText($result),
        );
        self::assertSame($before, $agent->messages());
    }

    public function testSummarizeContextReportsNoEligibleMessagesForFilter(): void
    {
        $messages = [
            Message::user('u0'),
            Message::assistant([new ToolUseBlock('lookup', 't1', [])]),
            Message::user([new ToolResultBlock('t1', 'success', [new TextBlock('result one')])]),
            Message::assistant([new ToolUseBlock('lookup', 't2', [])]),
            Message::user('u4'),
            ...$this->textMessages(8, 5),
        ];
        $agent = $this->agentWithMessages($messages);

        $result = $this->runTool($agent, AgenticContextTools::summarizeContext(), [
            'message_type' => 'messages',
        ]);

        self::assertSame(
            'No summarization performed: no "messages" messages found in range '
            . '(conversation has 13 messages).',
            $this->resultText($result),
        );
        self::assertCount(13, $agent->messages());
    }

    public function testSummarizeContextReportsSummarizationFailure(): void
    {
        $agent = new Agent(new AgentConfig(new AgenticScriptedModel([]), messages: $this->textMessages(15)));

        $result = $this->runTool($agent, AgenticContextTools::summarizeContext(), []);

        self::assertSame(
            'Summarization failed: Failed to generate summary: no response from model',
            $this->resultText($result),
        );
        self::assertCount(15, $agent->messages());
    }

    public function testSummarizeContextReportsModelReplyWithoutText(): void
    {
        $agent = new Agent(new AgentConfig(
            new AgenticScriptedModel([Events::toolUse('other_tool', 'tu-1', '{}')]),
            messages: $this->textMessages(15),
        ));

        $result = $this->runTool($agent, AgenticContextTools::summarizeContext(), []);

        self::assertSame(
            'Summarization failed: Failed to generate summary: model response contained no text',
            $this->resultText($result),
        );
    }

    public function testGenerateSummaryPromptsModelAndRerolsReplyAsUserMessage(): void
    {
        $model = new AgenticScriptedModel([Events::text('Conversation summary so far.')]);
        $eligible = [Message::user('one'), Message::assistant('two')];

        $summary = ContextCompression::generateSummary($eligible, $model);

        self::assertSame(Role::User, $summary->role);
        self::assertSame('Conversation summary so far.', $this->messageText($summary));
        self::assertCount(1, $summary->content);
        self::assertInstanceOf(TextBlock::class, $summary->content[0]);

        self::assertCount(3, $model->inputs[0]);
        self::assertSame($eligible[0], $model->inputs[0][0]);
        self::assertSame($eligible[1], $model->inputs[0][1]);
        $prompt = $model->inputs[0][2];
        self::assertSame(Role::User, $prompt->role);
        self::assertSame('Please summarize this conversation.', $this->messageText($prompt));
        self::assertSame(
            ContextCompression::DEFAULT_SUMMARIZATION_PROMPT,
            $model->options[0]?->systemPrompt,
        );
    }

    public function testGenerateSummaryHonorsSystemPromptOverride(): void
    {
        $model = new AgenticScriptedModel([Events::text('ok')]);

        $summary = ContextCompression::generateSummary(
            [Message::user('one')],
            $model,
            'Custom summarizer prompt.',
        );

        self::assertSame('Custom summarizer prompt.', $model->options[0]?->systemPrompt);
        self::assertSame('ok', $this->messageText($summary));
    }

    public function testGenerateSummaryThrowsWhenReplyHasNoText(): void
    {
        $model = new AgenticScriptedModel([Events::toolUse('other_tool', 'tu-1', '{}')]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to generate summary: model response contained no text');
        ContextCompression::generateSummary([Message::user('one')], $model);
    }

    public function testAsUserSummaryKeepsOnlyTextBlocksIncludingCitations(): void
    {
        $cited = new CitationsBlock(
            [['citedText' => 'source sentence', 'url' => 'https://example.com/a']],
            [['text' => 'cited sentence']],
        );
        $reply = Message::assistant([new TextBlock('plain'), $cited, new TextBlock('')]);

        $summary = ContextCompression::asUserSummary($reply);

        self::assertSame(Role::User, $summary->role);
        self::assertCount(3, $summary->content);
        self::assertInstanceOf(TextBlock::class, $summary->content[0]);
        self::assertSame('plain', $summary->content[0]->text);
        self::assertInstanceOf(TextBlock::class, $summary->content[1]);
        self::assertSame('cited sentence', $summary->content[1]->text);
        // An empty plain text block is still a text block and is kept verbatim.
        self::assertInstanceOf(TextBlock::class, $summary->content[2]);
        self::assertSame('', $summary->content[2]->text);
        self::assertNull($summary->trackingId);
    }

    public function testTruncateContextDropsOldestAtUserBoundaryWithExactResult(): void
    {
        $agent = $this->agent(13);
        $before = $agent->messages();

        $result = $this->runTool($agent, AgenticContextTools::truncateContext(), []);

        self::assertSame('Dropped 3 message(s). 10 remaining.', $this->resultText($result));

        $after = $agent->messages();
        self::assertCount(10, $after);
        self::assertSame($before[0], $after[0]);
        self::assertSame($before[4], $after[1]);
        self::assertSame($before[12], $after[9]);
    }

    public function testTruncateContextRequiresAUserTextTrimBoundary(): void
    {
        $messages = [Message::user('u0'), Message::assistant('a1'), Message::user('u2')];
        for ($i = 3; $i < 13; $i++) {
            $messages[] = Message::assistant("a$i");
        }
        $agent = $this->agentWithMessages($messages);
        $before = $agent->messages();

        $result = $this->runTool($agent, AgenticContextTools::truncateContext(), []);

        self::assertSame(
            'No messages dropped: no valid trim boundary exists between index 3 and 12 '
            . '(requires a plain user text message). Try a larger keep_recent or '
            . 'use summarize_context instead.',
            $this->resultText($result),
        );
        self::assertSame($before, $agent->messages());
    }

    public function testTruncateContextReportsTooFewMessages(): void
    {
        $small = $this->agent(2);
        $result = $this->runTool($small, AgenticContextTools::truncateContext(), []);
        self::assertSame(
            'No messages dropped: conversation only has 2 messages.',
            $this->resultText($result),
        );

        $five = $this->agent(5);
        $result = $this->runTool($five, AgenticContextTools::truncateContext(), [
            'keep_recent' => 20,
        ]);
        self::assertSame(
            'No messages dropped: conversation only has 5 messages.',
            $this->resultText($result),
        );
        self::assertCount(5, $five->messages());
    }

    public function testTruncateContextFilterPathsAndPinnedPairProtection(): void
    {
        $messages = [
            Message::user('u0'),
            Message::assistant([new ToolUseBlock('lookup', 't1', [])]),
            Message::user([new ToolResultBlock('t1', 'success', [new TextBlock('result one')])]),
            Message::user('u3'),
            ...$this->textMessages(9, 4),
        ];
        $toolsAgent = $this->agentWithMessages($messages);
        $before = $toolsAgent->messages();

        $result = $this->runTool($toolsAgent, AgenticContextTools::truncateContext(), [
            'message_type' => 'tools',
        ]);
        self::assertSame(
            'Dropped 2 "tools" message(s). 11 remaining.',
            $this->resultText($result),
        );
        $after = $toolsAgent->messages();
        self::assertCount(11, $after);
        self::assertSame($before[0], $after[0]);
        self::assertSame($before[3], $after[1]);

        $messagesAgent = $this->agentWithMessages($messages);
        $result = $this->runTool($messagesAgent, AgenticContextTools::truncateContext(), [
            'message_type' => 'messages',
        ]);
        self::assertSame(
            'No messages dropped: no "messages" messages found in range '
            . '(conversation has 13 messages).',
            $this->resultText($result),
        );

        $pinnedAgent = $this->agentWithMessages(MessagePinning::pin($messages, 1));
        $result = $this->runTool($pinnedAgent, AgenticContextTools::truncateContext(), [
            'message_type' => 'tools',
        ]);
        self::assertSame(
            'No messages dropped: no "tools" messages found in range '
            . '(conversation has 13 messages).',
            $this->resultText($result),
        );
    }

    public function testFindValidTrimPointWalksForwardSkippingInvalidBoundaries(): void
    {
        $assistantText = static fn (string $text): Message => Message::assistant($text);
        $userToolUse = static fn (string $id): Message => Message::user([new ToolUseBlock('lookup', $id, [])]);
        $userToolResult = static fn (string $id): Message => Message::user([
            new ToolResultBlock($id, 'success', [new TextBlock('result')]),
        ]);

        // Skips non-user roles.
        self::assertSame(1, ContextCompression::findValidTrimPoint([$assistantText('a'), Message::user('u')], 0));
        // A plain user message is a valid trim point immediately.
        self::assertSame(0, ContextCompression::findValidTrimPoint([Message::user('u')], 0));
        // A user toolUse immediately followed by its toolResult is acceptable.
        self::assertSame(
            0,
            ContextCompression::findValidTrimPoint([$userToolUse('t1'), $userToolResult('t1')], 0),
        );
        // An orphaned toolUse is skipped.
        self::assertSame(1, ContextCompression::findValidTrimPoint([$userToolUse('t1')], 0));
        // A toolResult is never a trim point.
        self::assertSame(
            1,
            ContextCompression::findValidTrimPoint([$userToolResult('t1'), Message::user('u')], 0),
        );
        // An empty conversation and an out-of-range start are returned unclamped.
        self::assertSame(0, ContextCompression::findValidTrimPoint([], 0));
        self::assertSame(2, ContextCompression::findValidTrimPoint([Message::user('u')], 2));
    }

    public function testMatchesMessageTypeClassifiesToolAndPlainMessages(): void
    {
        $toolUseMessage = Message::assistant([new ToolUseBlock('lookup', 't1', [])]);
        $toolResultMessage = Message::user([new ToolResultBlock('t1', 'success', [new TextBlock('r')])]);
        $textMessage = Message::user('plain');
        $mixedMessage = Message::assistant([new TextBlock('hi'), new ToolUseBlock('lookup', 't2', [])]);
        $emptyMessage = new Message(Role::User, []);

        foreach ([$toolUseMessage, $toolResultMessage, $textMessage, $mixedMessage, $emptyMessage] as $message) {
            self::assertTrue(ContextCompression::matchesMessageType($message, MessageType::All));
        }
        self::assertTrue(ContextCompression::matchesMessageType($toolUseMessage, MessageType::Tools));
        self::assertTrue(ContextCompression::matchesMessageType($toolResultMessage, MessageType::Tools));
        self::assertTrue(ContextCompression::matchesMessageType($mixedMessage, MessageType::Tools));
        self::assertFalse(ContextCompression::matchesMessageType($textMessage, MessageType::Tools));
        self::assertFalse(ContextCompression::matchesMessageType($emptyMessage, MessageType::Tools));
        self::assertTrue(ContextCompression::matchesMessageType($textMessage, MessageType::Messages));
        self::assertTrue(ContextCompression::matchesMessageType($emptyMessage, MessageType::Messages));
        self::assertFalse(ContextCompression::matchesMessageType($toolUseMessage, MessageType::Messages));
        self::assertFalse(ContextCompression::matchesMessageType($mixedMessage, MessageType::Messages));
    }

    public function testPinContextSelectsLastTurnAcrossTurnBoundary(): void
    {
        $agent = $this->turnAgent();

        $result = $this->runTool($agent, AgenticContextTools::pinContext(), [
            'select' => 'last_turn',
        ]);

        self::assertSame('Pinned 4 message(s).', $this->resultText($result));
        $messages = $agent->messages();
        self::assertCount(6, $messages);
        self::assertFalse(MessagePinning::hasPinnedFlag($messages[0]));
        self::assertFalse(MessagePinning::hasPinnedFlag($messages[1]));
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[2]));
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[3]));
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[4]));
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[5]));
    }

    public function testPinContextLastTurnWithFilters(): void
    {
        $userAgent = $this->turnAgent();
        $result = $this->runTool($userAgent, AgenticContextTools::pinContext(), [
            'select' => 'last_turn',
            'filter' => 'user',
        ]);
        self::assertSame('Pinned 1 message(s).', $this->resultText($result));
        $messages = $userAgent->messages();
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[2]));
        self::assertFalse(MessagePinning::hasPinnedFlag($messages[5]));

        $assistantAgent = $this->turnAgent();
        $result = $this->runTool($assistantAgent, AgenticContextTools::pinContext(), [
            'select' => 'last_turn',
            'filter' => 'assistant',
        ]);
        self::assertSame('Pinned 1 message(s).', $this->resultText($result));
        self::assertTrue(MessagePinning::hasPinnedFlag($assistantAgent->messages()[5]));

        $toolsAgent = $this->turnAgent();
        $result = $this->runTool($toolsAgent, AgenticContextTools::pinContext(), [
            'select' => 'last_turn',
            'filter' => 'tools',
        ]);
        self::assertSame('Pinned 2 message(s).', $this->resultText($result));
        $messages = $toolsAgent->messages();
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[3]));
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[4]));
        self::assertFalse(MessagePinning::hasPinnedFlag($messages[2]));
        self::assertFalse(MessagePinning::hasPinnedFlag($messages[5]));
    }

    public function testPinContextClampsNumericSelection(): void
    {
        $zero = $this->turnAgent();
        $result = $this->runTool($zero, AgenticContextTools::pinContext(), ['select' => 0]);
        self::assertSame('No matching messages found.', $this->resultText($result));
        foreach ($zero->messages() as $message) {
            self::assertFalse(MessagePinning::hasPinnedFlag($message));
        }

        $negative = $this->turnAgent();
        $result = $this->runTool($negative, AgenticContextTools::pinContext(), ['select' => -5]);
        self::assertSame('No matching messages found.', $this->resultText($result));
        self::assertCount(6, $negative->messages());

        $two = $this->turnAgent();
        $result = $this->runTool($two, AgenticContextTools::pinContext(), ['select' => 2]);
        self::assertSame('Pinned 2 message(s).', $this->resultText($result));
        $messages = $two->messages();
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[5]));
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[4]));
        self::assertFalse(MessagePinning::hasPinnedFlag($messages[3]));

        $huge = $this->turnAgent();
        $result = $this->runTool($huge, AgenticContextTools::pinContext(), ['select' => 99]);
        self::assertSame('Pinned 6 message(s).', $this->resultText($result));
        foreach ($huge->messages() as $message) {
            self::assertTrue(MessagePinning::hasPinnedFlag($message));
        }
    }

    public function testPinContextExplicitIndicesIncludingOutOfRange(): void
    {
        $valid = $this->turnAgent();
        $result = $this->runTool($valid, AgenticContextTools::pinContext(), ['select' => [1, 3, 5]]);
        self::assertSame('Pinned 3 message(s).', $this->resultText($result));
        $messages = $valid->messages();
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[1]));
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[3]));
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[5]));

        $mixed = $this->turnAgent();
        $result = $this->runTool($mixed, AgenticContextTools::pinContext(), ['select' => [0, 9]]);
        self::assertSame('Pinned 1 message(s).', $this->resultText($result));
        self::assertTrue(MessagePinning::hasPinnedFlag($mixed->messages()[0]));

        $allOutOfRange = $this->turnAgent();
        $result = $this->runTool($allOutOfRange, AgenticContextTools::pinContext(), ['select' => [9]]);
        self::assertSame(
            'All indices out of range (conversation has 6 messages).',
            $this->resultText($result),
        );

        $emptyList = $this->turnAgent();
        $result = $this->runTool($emptyList, AgenticContextTools::pinContext(), ['select' => []]);
        self::assertSame(
            'All indices out of range (conversation has 6 messages).',
            $this->resultText($result),
        );
    }

    public function testPinContextUnpinsSelectedMessages(): void
    {
        $agent = $this->turnAgent();
        $this->runTool($agent, AgenticContextTools::pinContext(), ['select' => [0, 1, 2]]);

        $result = $this->runTool($agent, AgenticContextTools::pinContext(), [
            'select' => [1],
            'action' => 'unpin',
        ]);

        self::assertSame('Unpinned 1 message(s).', $this->resultText($result));
        $messages = $agent->messages();
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[0]));
        self::assertFalse(MessagePinning::hasPinnedFlag($messages[1]));
        self::assertTrue(MessagePinning::hasPinnedFlag($messages[2]));
    }

    public function testPinContextReportsEmptyConversation(): void
    {
        $agent = new Agent(new AgentConfig(new AgenticScriptedModel([Events::text('ok')])));

        $result = $this->runTool($agent, AgenticContextTools::pinContext(), [
            'select' => 'last_turn',
        ]);

        self::assertSame('No messages in the conversation.', $this->resultText($result));
    }

    public function testContextStatusInjectionAppendsExactStatusTextToEventCopy(): void
    {
        $messages = [
            Message::user('first'),
            new Message(Role::User, [new TextBlock('latest')], ['usage' => ['inputTokens' => 1]], 'tracking-1'),
        ];
        $agent = new Agent(new AgentConfig(
            new TokenCountingModel(contextWindowLimit: 1000),
            messages: $messages,
        ));
        $event = new BeforeModelCallEvent($agent, $messages, null, $agent->model(), 250);

        ContextStatusInjection::create()($event);

        self::assertCount(2, $event->messages);
        self::assertSame($messages[0], $event->messages[0]);
        $injected = $event->messages[1];
        self::assertNotSame($messages[1], $injected);
        self::assertSame(Role::User, $injected->role);
        self::assertSame(['usage' => ['inputTokens' => 1]], $injected->metadata);
        self::assertNull($injected->trackingId);
        self::assertCount(2, $injected->content);
        self::assertInstanceOf(TextBlock::class, $injected->content[0]);
        self::assertSame('latest', $injected->content[0]->text);
        self::assertInstanceOf(TextBlock::class, $injected->content[1]);
        self::assertSame(
            "\n\n<context-status>\n<used>250 / 1,000 tokens (25.0%)</used>\n"
            . '<remaining>~750 tokens</remaining>' . "\n</context-status>",
            $injected->content[1]->text,
        );
        self::assertSame(1, $event->dynamicTrailingBlocks);

        // The live token count makes this block per-call: agent history is not modified.
        self::assertCount(1, $agent->messages()[1]->content);
        self::assertSame('tracking-1', $agent->messages()[1]->trackingId);
    }

    public function testContextStatusInjectionSkipsWithoutProjectionOrEmptyMessages(): void
    {
        $agent = new Agent(new AgentConfig(new TokenCountingModel(contextWindowLimit: 1000)));
        $messages = [Message::user('first'), Message::user('second')];

        $nullProjection = new BeforeModelCallEvent($agent, $messages, null, $agent->model(), null);
        ContextStatusInjection::create()($nullProjection);
        self::assertSame($messages, $nullProjection->messages);
        self::assertSame(0, $nullProjection->dynamicTrailingBlocks);

        $emptyMessages = new BeforeModelCallEvent($agent, [], null, $agent->model(), 250);
        ContextStatusInjection::create()($emptyMessages);
        self::assertSame([], $emptyMessages->messages);
        self::assertSame(0, $emptyMessages->dynamicTrailingBlocks);

        $assistantLast = new BeforeModelCallEvent(
            $agent,
            [Message::user('u'), Message::assistant('reply')],
            null,
            $agent->model(),
            250,
        );
        ContextStatusInjection::create()($assistantLast);
        $injected = $assistantLast->messages[1];
        self::assertCount(2, $injected->content);
        self::assertInstanceOf(TextBlock::class, $injected->content[1]);
        self::assertStringStartsWith("\n\n<context-status>", $injected->content[1]->text);
        // Appended non-user content never drives the trailing-block estimate.
        self::assertSame(0, $assistantLast->dynamicTrailingBlocks);
    }

    public function testContextStatusInjectionFallsBackToDefaultWindowLimit(): void
    {
        $agent = new Agent(new AgentConfig(new AgenticScriptedModel([Events::text('ok')])));
        $event = new BeforeModelCallEvent($agent, [Message::user('u')], null, null, 1_234_567);

        ContextStatusInjection::create()($event);

        $injected = $event->messages[0];
        self::assertCount(2, $injected->content);
        self::assertInstanceOf(TextBlock::class, $injected->content[1]);
        self::assertSame(
            "\n\n<context-status>\n<used>1,234,567 / 200,000 tokens (617.3%)</used>\n"
            . '<remaining>~0 tokens</remaining>' . "\n</context-status>",
            $injected->content[1]->text,
        );
    }

    public function testAgenticPresetRegistersToolsAndInjectsStatusDuringInvoke(): void
    {
        $model = new AgenticScriptedModel([Events::text('done')], contextWindowLimit: 1000);
        $agent = new Agent(new AgentConfig($model, contextManager: 'agentic'));

        $toolNames = array_map(
            static fn (ToolSpec $spec): string => $spec->name,
            $agent->toolRegistry()->specs(),
        );
        self::assertContains('summarize_context', $toolNames);
        self::assertContains('truncate_context', $toolNames);
        self::assertContains('pin_context', $toolNames);

        $agent->invoke('check my context');

        self::assertCount(1, $model->inputs);
        $firstCall = $model->inputs[0];
        $lastMessage = $firstCall[count($firstCall) - 1];
        self::assertSame(Role::User, $lastMessage->role);
        $statusBlock = $lastMessage->content[1] ?? null;
        self::assertInstanceOf(TextBlock::class, $statusBlock);
        self::assertMatchesRegularExpression(
            '#^\n\n<context-status>\n<used>\d+(,\d+)* / 1,000 tokens \(\d+\.\d+%\)</used>'
            . '\n<remaining>~\d+(,\d+)* tokens</remaining>\n</context-status>$#',
            $statusBlock->text,
        );

        // Agent history keeps the original user message without the per-call status block.
        self::assertCount(1, $agent->messages()[0]->content);
        self::assertSame('check my context', $this->messageText($agent->messages()[0]));
    }

    /**
     * @return list<Message>
     */
    private function textMessages(int $count, int $start = 0): array
    {
        $messages = [];
        for ($i = $start; $i < $start + $count; $i++) {
            $messages[] = $i % 2 === 0 ? Message::user("u$i") : Message::assistant("a$i");
        }

        return $messages;
    }

    /**
     * @return list<Message>
     */
    private function turnConversation(): array
    {
        return [
            Message::user('constraints'),
            Message::assistant('assistant overview'),
            Message::user('turn input'),
            Message::assistant([new ToolUseBlock('lookup', 't1', [])]),
            Message::user([new ToolResultBlock('t1', 'success', [new TextBlock('result one')])]),
            Message::assistant('final answer'),
        ];
    }

    /**
     * @param list<Message> $messages
     */
    private function agentWithMessages(array $messages): Agent
    {
        return new Agent(new AgentConfig(
            new AgenticScriptedModel([Events::text('Discussion summary.')], contextWindowLimit: 1000),
            messages: $messages,
        ));
    }

    private function agent(int $messageCount): Agent
    {
        return new Agent(new AgentConfig(
            new AgenticScriptedModel([Events::text('Discussion summary.')], contextWindowLimit: 1000),
            messages: $this->textMessages($messageCount),
        ));
    }

    private function turnAgent(): Agent
    {
        return $this->agentWithMessages($this->turnConversation());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runTool(Agent $agent, Tool $tool, array $input): ToolResultBlock
    {
        $generator = $tool->stream(new ToolContext(
            new ToolUseBlock($tool->name(), 'agentic-tool-1', $input),
            $agent,
            new StateStore(),
        ));
        iterator_to_array($generator, false);

        $result = $generator->getReturn();
        self::assertInstanceOf(ToolResultBlock::class, $result);

        return $result;
    }

    private function resultText(ToolResultBlock $result): string
    {
        $block = $result->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $block);

        return $block->text;
    }

    private function messageText(Message $message): string
    {
        return $message->text();
    }
}
