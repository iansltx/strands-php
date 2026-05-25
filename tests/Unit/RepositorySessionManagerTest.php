<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Snapshot;
use Strands\Conversation\SlidingWindowConversationManager;
use Strands\Messages\Message;
use Strands\Session\RepositorySessionManager;
use Strands\Tests\Fixtures\InMemorySessionRepository;

final class RepositorySessionManagerTest extends TestCase
{
    public function testRepositorySessionManagerRoundTripsSnapshots(): void
    {
        $repository = new InMemorySessionRepository();
        $manager = new RepositorySessionManager(
            $repository,
            static fn(): string => "generated-snapshot",
        );
        $snapshot = $this->snapshot("saved");

        $snapshotId = $manager->save("session-1", $snapshot);
        $loaded = $manager->load("session-1", "generated-snapshot");
        $latest = $manager->loadLatest("session-1");

        self::assertSame("generated-snapshot", $snapshotId);
        self::assertSame(["generated-snapshot"], $manager->list("session-1"));
        self::assertInstanceOf(Snapshot::class, $latest);
        self::assertSame($snapshot->toArray(), $loaded->toArray());
        self::assertSame($snapshot->toArray(), $latest->toArray());
    }

    public function testRepositorySessionManagerDeleteClearsSessionAndMissingLoadThrows(): void
    {
        $repository = new InMemorySessionRepository();
        $manager = new RepositorySessionManager($repository);

        $manager->save("session-1", $this->snapshot("saved"), "snap-1");
        $manager->delete("session-1");

        self::assertSame([], $manager->list("session-1"));
        self::assertNull($manager->loadLatest("session-1"));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Snapshot "missing" does not exist for session "session-1".',
        );

        $manager->load("session-1", "missing");
    }

    private function snapshot(string $text): Snapshot
    {
        return new Snapshot(
            messages: [Message::assistant($text)],
            appState: ["count" => 1],
            modelState: ["response_id" => "resp_1"],
            systemPrompt: "Prompt",
            conversationManagerClass: SlidingWindowConversationManager::class,
            conversationManagerState: ["windowSize" => 2],
            interruptState: [],
        );
    }
}
