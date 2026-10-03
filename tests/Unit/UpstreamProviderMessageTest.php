<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Messages\AudioBlock;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\S3Location;
use Strands\Models\Usage;

final class UpstreamProviderMessageTest extends TestCase
{
    public function testAudioBytesAndLocationsRoundTripThroughMessages(): void
    {
        $message = new Message(Role::User, [
            new AudioBlock('wav', ['bytes' => 'audio']),
            new AudioBlock('mp3', ['location' => new S3Location('s3://bucket/audio.mp3')]),
        ], ['pinned' => true], 'durable-id');
        $serialized = $message->toArray();

        self::assertSame('audioBlock', $message->content[0]->type());
        self::assertSame('s3://bucket/audio.mp3', $serialized['content'][1]['audio']['source']['location']['uri']);
        self::assertSame('durable-id', $serialized['tracking_id'] ?? null);
        self::assertSame($serialized, Message::fromArray($serialized)->toArray());
        self::assertSame($serialized['content'][0], $message->content[0]->jsonSerialize());
        self::assertInstanceOf(AudioBlock::class, ContentBlockFactory::fromArray($serialized['content'][0]));
    }

    public function testTrackingIdentifiersAcceptTypescriptHydrationAlias(): void
    {
        self::assertSame('ts-id', Message::fromArray(['role' => 'user', 'content' => [], 'id' => 'ts-id'])->trackingId);
        self::assertArrayNotHasKey('tracking_id', Message::user('legacy')->toArray());
    }

    public function testAudioRejectsAmbiguousSources(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AudioBlock('wav', ['bytes' => 'audio', 'location' => ['uri' => 's3://bucket/audio']]);
    }

    public function testAudioRejectsMissingSources(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AudioBlock('wav', []);
    }

    public function testResponsesUsageIncludesCacheReadAndWriteTokens(): void
    {
        $usage = Usage::fromArray([
            'input_tokens' => 100,
            'output_tokens' => 5,
            'input_tokens_details' => ['cached_tokens' => 80, 'cache_write_tokens' => 20],
        ]);
        self::assertSame(80, $usage->cacheReadInputTokens);
        self::assertSame(20, $usage->cacheWriteInputTokens);
        self::assertSame(105, $usage->totalTokens());
    }

    public function testChatUsageIncludesCacheWriteTokensWithoutDoubleCounting(): void
    {
        $usage = Usage::fromArray([
            'prompt_tokens' => 100,
            'completion_tokens' => 5,
            'prompt_tokens_details' => ['cached_tokens' => 80, 'cache_write_tokens' => 20],
        ]);
        self::assertSame(80, $usage->cacheReadInputTokens);
        self::assertSame(20, $usage->cacheWriteInputTokens);
        self::assertSame(105, $usage->totalTokens());
    }
}
