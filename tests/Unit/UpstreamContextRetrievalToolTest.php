<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\ContextManager\RetrievalTool;
use Strands\ContextManager\Stash;
use Strands\Exceptions\ToolException;
use Strands\Exceptions\ToolValidationError;
use Strands\Messages\AudioBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Storage\InMemoryStorage;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;

final class UpstreamContextRetrievalToolTest extends TestCase
{
    public function testToolNameSpecAndSchemaMatchUpstream(): void
    {
        $tool = RetrievalTool::create($this->stash());

        self::assertSame('retrieve_context', $tool->name());
        self::assertSame('retrieve_context', $tool->spec()->name);
        self::assertSame($tool->description(), $tool->spec()->description);
        self::assertStringStartsWith('Retrieve content that was offloaded from context.', $tool->description());
        self::assertStringContainsString(
            "Options:\n"
            . '  - pattern: regex/keyword to find matching lines with context' . "\n"
            . '  - line_range: { start, end } to read a specific span' . "\n"
            . '  - Without pattern/line_range: returns the full original content',
            $tool->description(),
        );
        self::assertStringContainsString(
            '  { reference: "tu_abc123", pattern: "error" }' . "\n"
            . '  { reference: "tu_abc123", line_range: { start: 10, end: 25 } }' . "\n"
            . '  { reference: "tu_abc123" }',
            $tool->description(),
        );

        $schema = $tool->spec()->inputSchema;
        self::assertSame(['reference'], $schema['required'] ?? null);
        $properties = $schema['properties'] ?? null;
        self::assertIsArray($properties);
        self::assertSame(
            ['type' => 'string', 'description' => 'The ID inside the [ref: <id>] marker.'],
            $properties['reference'] ?? null,
        );
        $lineRangeSchema = $properties['line_range'] ?? null;
        self::assertIsArray($lineRangeSchema);
        self::assertSame(['start', 'end'], $lineRangeSchema['required'] ?? null);
        $lineRangeProperties = $lineRangeSchema['properties'] ?? null;
        self::assertIsArray($lineRangeProperties);
        self::assertSame(
            ['type' => 'integer', 'minimum' => 1, 'description' => 'First line to return.'],
            $lineRangeProperties['start'] ?? null,
        );
        self::assertSame(
            ['type' => 'integer', 'minimum' => 0, 'description' => 'Lines of context around each match (default: 5).'],
            $properties['context_lines'] ?? null,
        );
    }

    public function testMissingReferenceProducesTheUpstreamError(): void
    {
        $tool = RetrievalTool::create($this->stash());

        $result = $this->runTool($tool, ['reference' => 'nope_0']);

        self::assertSame('error', $result->status);
        self::assertStringStartsWith('Error: reference not found: nope_0.', $this->textOf($result));
        self::assertInstanceOf(ToolException::class, $result->error);
        self::assertStringContainsString('Pass only the ID', $result->error->getMessage());
    }

    public function testFullRetrievalRestoresTextAndCapsLongOutput(): void
    {
        $stash = $this->stash();
        $stash->storeMessage(Message::user(new TextBlock('0123456789')));

        $result = $this->runTool(RetrievalTool::create($stash), ['reference' => 'unknown_0']);
        self::assertSame('success', $result->status);
        self::assertSame('0123456789', $this->textOf($result));

        // One token of budget means four characters before the truncation suffix.
        $capped = $this->runTool(RetrievalTool::create($stash, 1), ['reference' => 'unknown_0']);
        self::assertSame("0123\n\n[truncated]", $this->textOf($capped));
    }

    public function testFullRetrievalRestoresTypedJsonContent(): void
    {
        $stash = $this->stash();
        $stash->storeMessage(Message::user(new JsonBlock(['k' => 'ENDVALUE'])));

        $result = $this->runTool(RetrievalTool::create($stash), ['reference' => 'unknown_0']);

        self::assertSame('success', $result->status);
        self::assertEquals([new JsonBlock(['k' => 'ENDVALUE'])], $result->content);
    }

    public function testReferenceIdsResolveEveryIndexedItemBeforeAnExactKey(): void
    {
        $archive = $this->stash();
        $archive->store('tool', 7, '{"text":"exact key"}');
        $archive->store('tool_7', 12, '{"text":"second"}');
        $archive->store('tool_7', 2, '{"text":"first"}');
        $archive->store('tool_7_other', 0, '{"text":"unrelated"}');
        $tool = RetrievalTool::create($archive);

        $result = $this->runTool($tool, ['reference' => ' tool_7 ']);

        self::assertSame('success', $result->status);
        self::assertEquals([new TextBlock('first'), new TextBlock('second')], $result->content);
        $search = $this->runTool($tool, ['reference' => 'tool_7', 'pattern' => 'second', 'context_lines' => 0]);
        self::assertSame("[1 match for /second/]\n\n> 2| second", $this->textOf($search));
    }

    public function testMessageRangeRestoresTheOriginalMediaAndSurvivesAnotherWriteFromTheSameHead(): void
    {
        $archive = $this->stash();
        $image = new ImageBlock('png', ['bytes' => "\x89PNG\r\n\x1a\n\x00\x01"]);
        $first = new Message(Role::User, [new TextBlock('opening'), $image], trackingId: 'head');
        $messages = [$first, Message::assistant('earlier answer')];
        $reference = $archive->storeRemoved($messages);
        $later = $archive->storeRemoved([$first, Message::assistant('later answer')]);

        self::assertNotSame($reference, $later);
        self::assertSame($reference, $archive->storeRemoved($messages));
        $result = $this->runTool(RetrievalTool::create($archive), ['reference' => $reference]);
        self::assertSame('success', $result->status);
        self::assertEquals([
            new TextBlock("\n---\n[user]"), new TextBlock('opening'), $image,
            new TextBlock("\n---\n[assistant]"), new TextBlock('earlier answer'),
        ], $result->content);
    }

    public function testPlaceholderMetadataRoundTripsAndNeverReplacesOriginalContent(): void
    {
        $archive = $this->stash();
        $placeholder = new OffloadedBlock('[Dropped] [ref: head_0]', 'drop', 'head_0', 300);
        $message = new Message(Role::Assistant, [$placeholder], trackingId: 'head');
        self::assertEquals($message, Message::fromArray($message->toArray()));
        $archive->store('head', 0, '{"text":"original"}');
        $archive->storeMessage($message);
        self::assertSame(['text' => 'original'], $archive->retrieve('head_0'));

        $archive->store('stale', 0, Json::encode($placeholder));
        $result = $this->runTool(RetrievalTool::create($archive), ['reference' => 'stale']);
        self::assertSame('error', $result->status);
        self::assertStringContainsString('no longer available', $this->textOf($result));
    }

    public function testImageContentIsRestoredAsAMediaBlockWithRawBytes(): void
    {
        $stash = $this->stash();
        $raw = "\x89PNG\r\n\x1a\n\x00\x01";
        $stash->storeMessage(Message::user(new ToolResultBlock('img-1', 'success', [
            new ImageBlock('png', ['bytes' => $raw]),
        ])));

        $result = $this->runTool(RetrievalTool::create($stash), ['reference' => 'img-1_0']);

        self::assertSame('success', $result->status);
        self::assertCount(1, $result->content);
        $block = $result->content[0] ?? null;
        self::assertInstanceOf(ImageBlock::class, $block);
        self::assertSame('png', $block->format);
        self::assertSame($raw, $block->source['bytes'] ?? null);
    }

    public function testPatternSearchReturnsLineNumbersAndContext(): void
    {
        $stash = $this->stash();
        $stash->storeMessage(Message::user(new TextBlock("a\nneedle\nc\nd\ne")));

        $result = $this->runTool(RetrievalTool::create($stash), [
            'reference' => 'unknown_0',
            'pattern' => 'needle',
        ]);
        self::assertSame('success', $result->status);
        self::assertSame(
            "[1 match for /needle/]\n\n  1| a\n> 2| needle\n  3| c\n  4| d\n  5| e",
            $this->textOf($result),
        );

        $tight = $this->runTool(RetrievalTool::create($stash), [
            'reference' => 'unknown_0',
            'pattern' => 'needle',
            'context_lines' => 0,
        ]);
        self::assertSame("[1 match for /needle/]\n\n> 2| needle", $this->textOf($tight));
    }

    public function testPatternSearchReadsJsonContentAsPrettyText(): void
    {
        $stash = $this->stash();
        $stash->storeMessage(Message::user(new JsonBlock(['level' => 'error line'])));

        $result = $this->runTool(RetrievalTool::create($stash), [
            'reference' => 'unknown_0',
            'pattern' => 'error',
        ]);

        self::assertSame('success', $result->status);
        self::assertSame(
            "[1 match for /error/]\n\n  1| {\n> 2|   \"level\": \"error line\"\n  3| }",
            $this->textOf($result),
        );
    }

    public function testPatternSearchRejectsNonTextContent(): void
    {
        $stash = $this->stash();
        $stash->storeMessage(Message::user(new AudioBlock('wav', ['bytes' => "\x00\x01"])));

        $result = $this->runTool(RetrievalTool::create($stash), [
            'reference' => 'unknown_0',
            'pattern' => 'anything',
        ]);

        self::assertSame('error', $result->status);
        self::assertSame(
            'Error: cannot search non-text content. Omit pattern/line_range to retrieve full content.',
            $this->textOf($result),
        );
        self::assertInstanceOf(ToolException::class, $result->error);
    }

    public function testLineRangeReadsASpanThroughTheTool(): void
    {
        $stash = $this->stash();
        $stash->storeMessage(Message::user(new TextBlock("a\nb\nc\nd\ne\nf")));

        $result = $this->runTool(RetrievalTool::create($stash), [
            'reference' => 'unknown_0',
            'line_range' => ['start' => 2, 'end' => 4],
        ]);

        self::assertSame('success', $result->status);
        self::assertSame("[Lines 2-4 of 6]\n\n  2| b\n  3| c\n  4| d", $this->textOf($result));
    }

    public function testOutOfRangeLineRangeSurfacesTheSearchError(): void
    {
        $stash = $this->stash();
        $stash->storeMessage(Message::user(new TextBlock("a\nb\nc\nd\ne\nf")));

        $result = $this->runTool(RetrievalTool::create($stash), [
            'reference' => 'unknown_0',
            'line_range' => ['start' => 0, 'end' => 2],
        ]);

        self::assertSame('error', $result->status);
        self::assertSame('Error: line_range.start (0) must be >= 1.', $this->textOf($result));
        self::assertInstanceOf(ToolException::class, $result->error);
    }

    public function testLineRangeMissingBoundsIsRejectedByTheSchema(): void
    {
        $stash = $this->stash();
        $stash->storeMessage(Message::user(new TextBlock("a\nb\nc\nd\ne\nf")));

        $result = $this->runTool(RetrievalTool::create($stash), [
            'reference' => 'unknown_0',
            'line_range' => ['end' => 3],
        ]);

        self::assertSame('error', $result->status);
        self::assertSame('Error: Missing required property "line_range.start".', $this->textOf($result));
        self::assertInstanceOf(ToolValidationError::class, $result->error);
    }

    public function testRetrievalToolUseIdsTrackAssistantCallsOnly(): void
    {
        $assistant = Message::assistant([
            new ToolUseBlock('other', 'o1'),
            new ToolUseBlock(RetrievalTool::NAME, 'r1'),
        ]);
        self::assertSame(['r1'], RetrievalTool::retrievalToolUseIds($assistant));

        $userToolCall = Message::user(new ToolUseBlock(RetrievalTool::NAME, 'r2'));
        self::assertSame([], RetrievalTool::retrievalToolUseIds($userToolCall));

        self::assertSame([], RetrievalTool::retrievalToolUseIds(Message::assistant('text only')));
    }

    private function stash(): Stash
    {
        return new Stash(new InMemoryStorage(), 'session-1', 'agent-1');
    }

    /** @param array<string, mixed> $input */
    private function runTool(Tool $tool, array $input): ToolResultBlock
    {
        $generator = $tool->stream(new ToolContext(
            new ToolUseBlock(RetrievalTool::NAME, 'tool-1', $input),
            new Agent(new AgentConfig(new ScriptedModel([Events::text('ok')]))),
            new StateStore(),
        ));
        iterator_to_array($generator, false);

        $result = $generator->getReturn();
        self::assertInstanceOf(ToolResultBlock::class, $result);

        return $result;
    }

    private function textOf(ToolResultBlock $result): string
    {
        $block = $result->content[0] ?? null;
        self::assertInstanceOf(TextBlock::class, $block);

        return $block->text;
    }
}
