<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Strands\Messages\CachePointBlock;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\DocumentBlock;
use Strands\Messages\GuardContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\S3Location;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Messages\VideoBlock;

#[CoversClass(Message::class)]
final class MessageTest extends TestCase
{
    public function testMessageSerializesAndHydratesContentBlocks(): void
    {
        $message = new Message(Role::Assistant, [
            new TextBlock('hello'),
            new JsonBlock(['ok' => true]),
            new ToolUseBlock('lookup', 'tool-1', ['q' => 'php'], 'sig'),
            new ToolResultBlock('tool-1', 'success', [new TextBlock('done')]),
            new ReasoningBlock('thinking', 'sig2'),
            new CachePointBlock(),
            new GuardContentBlock(text: ['qualifiers' => ['query'], 'text' => 'safe']),
            new ImageBlock('png', ['url' => 'https://example.com/a.png']),
            new VideoBlock('mp4', ['location' => new S3Location('s3://bucket/video.mp4')]),
            new DocumentBlock('doc', 'md', ['text' => '# hi'], ['enabled' => true], 'context'),
        ]);

        $array = $message->toArray();
        self::assertSame('assistant', $array['role']);
        self::assertSame('hello', $array['content'][0]['text']);
        self::assertSame('lookup', $array['content'][2]['toolUse']['name']);
        self::assertSame('s3://bucket/video.mp4', $array['content'][8]['video']['source']['location']['uri']);

        $hydrated = Message::fromArray($array);
        self::assertSame($array, $hydrated->toArray());
        self::assertSame('hello', $hydrated->text());
        self::assertCount(1, $hydrated->toolUses());
    }

    public function testContentBlockFactoryRejectsUnknownShape(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ContentBlockFactory::fromArray(['unknown' => true]);
    }

    public function testGuardContentRequiresExactlyOneVariant(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new GuardContentBlock();
    }

    public function testMediaSourcesValidateVariantCounts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ImageBlock('png', ['url' => 'https://example.com/a.png', 'bytes' => 'abc']);
    }
}
