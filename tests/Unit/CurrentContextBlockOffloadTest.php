<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\ContextManager\Archive;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\Offload;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\RetrievalTool;
use Strands\ContextManager\Stash;
use Strands\ContextManager\TruncateConfig;
use Strands\Messages\ContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\InjectedBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Storage\InMemoryStorage;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\TokenCountingModel;
use Strands\Tools\ToolContext;

final class CurrentContextBlockOffloadTest extends TestCase
{
    public function testDroppingATruncatedResultKeepsItsArchiveReferenceAndOriginalSize(): void
    {
        $archive = new Archive(new InMemoryStorage(), 'session', 'agent');
        $first = new TextBlock(str_repeat('text ', 160));
        $second = new JsonBlock(['count' => 42]);
        $third = new ImageBlock('png', ['bytes' => "\x00\xff"]);
        $error = new \RuntimeException('tool failed');
        $result = new ToolResultBlock('lookup-call', 'error', [$first, $second, $third], $error);
        $agent = new Agent(new AgentConfig(new TokenCountingModel(static fn (): int => 20)));
        $context = new ContextState([Message::user($result)], $agent, 0.2, archive: $archive);
        $truncate = Offload::truncate(OffloadTarget::ToolResultErrors, new TruncateConfig(1));
        $drop = Offload::drop(OffloadTarget::ToolResultErrors);

        self::assertTrue($truncate->apply($context));

        $truncated = $context->messages[0]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $truncated);
        self::assertSame($error, $truncated->error);
        self::assertSame($third, $truncated->content[1]);
        $preview = $truncated->content[0];
        self::assertInstanceOf(OffloadedBlock::class, $preview);
        self::assertSame('truncate', $preview->method);
        self::assertSame('lookup-call', $preview->ref);
        self::assertSame(20, $preview->tokens);
        self::assertFalse($truncate->apply($context));

        $archive->storeMessage($context->messages[0]);
        self::assertTrue($drop->apply($context));
        self::assertFalse($drop->apply($context));

        $dropped = $context->messages[0]->content[0];
        self::assertInstanceOf(ToolResultBlock::class, $dropped);
        self::assertSame($error, $dropped->error);
        self::assertSame('error', $dropped->status);
        $marker = $dropped->content[0];
        self::assertInstanceOf(OffloadedBlock::class, $marker);
        self::assertSame('drop', $marker->method);
        self::assertSame($preview->ref, $marker->ref);
        self::assertSame(40, $marker->tokens);
        $tool = RetrievalTool::create($archive);
        $stream = $tool->stream(new ToolContext(
            new ToolUseBlock($tool->name(), 'get', ['reference' => $marker->ref]),
            $agent,
            new StateStore(),
        ));
        iterator_to_array($stream, false);
        $retrieved = $stream->getReturn();
        self::assertInstanceOf(ToolResultBlock::class, $retrieved);
        self::assertSame('success', $retrieved->status);
        self::assertEquals([$first, $second, $third], $retrieved->content);
    }

    public function testShiftedContentKeepsBothArchiveReferencesResolvable(): void
    {
        $archive = new Archive(new InMemoryStorage(), 'session', 'agent');
        $original = new Message(Role::User, [new TextBlock('old field')], trackingId: 'stable-id');
        $archive->storeMessage($original);
        $updated = new Message(Role::User, [new TextBlock('a block moved here')], trackingId: 'stable-id');
        $context = new ContextState([$updated], new Agent(new AgentConfig(new TokenCountingModel())), 0.2, archive: $archive);

        self::assertTrue(Offload::drop(OffloadTarget::UserText)->apply($context));

        $marker = $context->messages[0]->content[0];
        self::assertInstanceOf(OffloadedBlock::class, $marker);
        self::assertNotNull($marker->ref);
        self::assertNotSame('stable-id_0', $marker->ref);
        self::assertSame(['text' => 'old field'], $archive->retrieve('stable-id_0'));
        self::assertSame(['text' => 'a block moved here'], $archive->retrieve($marker->ref));
    }

    public function testArchiveIsOnlyAskedToWriteWhenTheBlockIsReplaced(): void
    {
        $archive = new class (new InMemoryStorage(), 'session', 'agent') extends Archive {
            public int $writes = 0;

            public function ensureArchived(ContentBlock $block, Message $message, int $blockIndex): ?string
            {
                $this->writes++;
                throw new \RuntimeException('storage unavailable');
            }
        };
        $agent = new Agent(new AgentConfig(new TokenCountingModel()));
        $strategy = Offload::truncate(OffloadTarget::UserText, new TruncateConfig(1));
        $short = new ContextState([Message::user('fits')], $agent, 0.2, archive: $archive);
        $long = new ContextState([Message::user(str_repeat('large', 100))], $agent, 0.2, archive: $archive);

        self::assertFalse($strategy->apply($short));
        self::assertSame(0, $archive->writes);
        self::assertTrue($strategy->apply($long));
        self::assertSame(1, $archive->writes);
        $marker = $long->messages[0]->content[0];
        self::assertInstanceOf(OffloadedBlock::class, $marker);
        self::assertNull($marker->ref);
        self::assertStringNotContainsString('[ref:', $marker->text);
    }

    public function testSharedEagerStrategyUsesTheArchiveAttachedToEachAgent(): void
    {
        $storage = new InMemoryStorage();
        $first = new Agent(new AgentConfig(new TokenCountingModel(null, [Events::text('ok')])));
        $second = new Agent(new AgentConfig(new TokenCountingModel(null, [Events::text('ok')])));
        $firstArchive = new Stash($storage, 'session', 'first');
        $secondArchive = new Stash($storage, 'session', 'second');
        $strategy = Offload::drop(OffloadTarget::UserText);
        $strategy->init($first, $firstArchive);
        $strategy->init($second, $secondArchive);

        self::assertSame('ok', $first->invoke('first original')->text());
        self::assertSame('ok', $second->invoke('second original')->text());

        $firstMarker = $first->messages()[0]->content[0];
        $secondMarker = $second->messages()[0]->content[0];
        self::assertInstanceOf(OffloadedBlock::class, $firstMarker);
        self::assertInstanceOf(OffloadedBlock::class, $secondMarker);
        self::assertNotNull($firstMarker->ref);
        self::assertNotNull($secondMarker->ref);
        self::assertSame(['text' => 'first original'], $firstArchive->retrieve($firstMarker->ref));
        self::assertSame(['text' => 'second original'], $secondArchive->retrieve($secondMarker->ref));
    }

    public function testEagerStrategiesLeaveBlankInjectedAndEmptyResultsAlone(): void
    {
        $message = Message::user([new TextBlock('  '), new InjectedBlock('transient context', 'test'), new ToolResultBlock('x', 'success', [])]);
        $archive = new Archive(new InMemoryStorage(), 'session', 'agent');
        $context = new ContextState([$message], new Agent(new AgentConfig(new TokenCountingModel())), 0.2, archive: $archive);

        self::assertFalse(Offload::drop(OffloadTarget::UserText)->apply($context));
        self::assertFalse(Offload::drop(OffloadTarget::ToolResults)->apply($context));
        self::assertSame([$message], $context->messages);
        self::assertSame([], $archive->list());
    }
}
