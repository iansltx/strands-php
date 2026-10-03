<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\ContextManager\Stash;
use Strands\Messages\CachePointBlock;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\ReasoningBlock;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\NamespacedStorage;

final class UpstreamContextStashTest extends TestCase
{
    /** Raw bytes that are not valid UTF-8, forcing base64 encoding in the stash. */
    private const RAW_BYTES = "\x80\x81\xff\x00\xfe\x7f";

    public function testStoreReturnsDeterministicKeysAndRetrievesDecodedValues(): void
    {
        $stash = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');

        self::assertSame('tu_abc_0', $stash->store('tu_abc', 0, '{"text":"one"}'));
        self::assertSame('tu_abc_1', $stash->store('tu_abc', 1, '{"json":{"a":2}}'));
        self::assertSame(['tu_abc_0', 'tu_abc_1'], $stash->list());
        self::assertSame(['text' => 'one'], $this->retrieveArray($stash, 'tu_abc_0'));
        self::assertSame(['json' => ['a' => 2]], $this->retrieveArray($stash, 'tu_abc_1'));

        $stash->delete('tu_abc_0');
        self::assertSame(['tu_abc_1'], $stash->list());
        self::assertNull($stash->retrieve('tu_abc_0'));
        self::assertNull($stash->retrieve('missing'));
    }

    public function testRefsFollowToolUseIdsOrTheMessageTrackingId(): void
    {
        $stash = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');
        $toolResult = new ToolResultBlock('tu-1', 'success', [
            new TextBlock('alpha'),
            new JsonBlock(['b' => 2]),
            new ImageBlock('png', ['bytes' => self::RAW_BYTES]),
        ]);
        $trackedMessage = new Message(Role::User, [$toolResult], null, 'msg-7');

        self::assertSame(
            ['tu-1_0', 'tu-1_1', 'tu-1_2'],
            $stash->refsFor($toolResult, $trackedMessage, 0),
        );

        $text = new TextBlock('hello');
        self::assertSame('msg-7_0', $stash->refsFor($text, $trackedMessage, 0)[0]);
        self::assertSame('msg-7_2', $stash->refsFor($text, $trackedMessage, 2)[0]);

        $untracked = new Message(Role::User, [$text]);
        self::assertSame('unknown_2', $stash->refsFor($text, $untracked, 2)[0]);
    }

    public function testKeepExistingLeavesStoredEntriesUntouched(): void
    {
        $stash = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');
        $stash->store('tu', 0, '{"text":"first"}');

        self::assertSame('tu_0', $stash->store('tu', 0, '{"text":"second"}', keepExisting: true));
        self::assertSame(['text' => 'first'], $this->retrieveArray($stash, 'tu_0'));

        self::assertSame('tu_0', $stash->store('tu', 0, '{"text":"second"}'));
        self::assertSame(['text' => 'second'], $this->retrieveArray($stash, 'tu_0'));
    }

    public function testStoreMessageSkipsRequestedToolResultsAndOpaqueBlocks(): void
    {
        $stash = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');
        $message = new Message(Role::User, [
            new ToolResultBlock('tool-1', 'success', [new TextBlock('a'), new JsonBlock(['b' => 2])]),
            new ToolResultBlock('tool-2', 'success', [new TextBlock('skip me')]),
            new ToolUseBlock('calc', 'tool-1', []),
            new ReasoningBlock('thinking'),
            new CachePointBlock(),
            new TextBlock('plain text'),
        ], null, 'msg-9');

        $stash->storeMessage($message, ['tool-2']);

        self::assertSame(['msg-9_5', 'tool-1_0', 'tool-1_1'], $stash->list());
        self::assertSame(['text' => 'a'], $this->retrieveArray($stash, 'tool-1_0'));
        self::assertSame(['json' => ['b' => 2]], $this->retrieveArray($stash, 'tool-1_1'));
        self::assertSame(['text' => 'plain text'], $this->retrieveArray($stash, 'msg-9_5'));

        // An empty skip set is falsy upstream and requests nothing.
        $fresh = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');
        $fresh->storeMessage($message, []);
        self::assertContains('tool-2_0', $fresh->list());

        $untracked = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');
        $untracked->storeMessage(Message::user(new TextBlock('plain')));
        self::assertSame(['unknown_0'], $untracked->list());
    }

    public function testToolResultContentIsStoredSubBlockBySubBlock(): void
    {
        $stash = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');
        $stash->storeMessage(Message::user(new ToolResultBlock('img-1', 'success', [
            new TextBlock('caption'),
            new ImageBlock('png', ['bytes' => self::RAW_BYTES]),
        ])));

        self::assertSame(['img-1_0', 'img-1_1'], $stash->list());
        self::assertSame(['text' => 'caption'], $this->retrieveArray($stash, 'img-1_0'));
        self::assertSame(
            ['image' => ['format' => 'png', 'source' => ['bytes' => self::RAW_BYTES]]],
            $this->retrieveArray($stash, 'img-1_1'),
        );
    }

    public function testBinaryBytesRoundTripThroughBase64Encoding(): void
    {
        $stash = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');
        $image = new ImageBlock('png', ['bytes' => self::RAW_BYTES]);
        $stash->storeMessage(new Message(Role::User, [$image], null, 'msg-1'));

        $value = $this->retrieveArray($stash, 'msg-1_0');
        self::assertSame(self::RAW_BYTES, $value['image']['source']['bytes'] ?? null);

        $restored = ContentBlockFactory::fromArray($value);
        self::assertInstanceOf(ImageBlock::class, $restored);
        self::assertSame(self::RAW_BYTES, $restored->source['bytes'] ?? null);
    }

    public function testTakeAndLoadSnapshotRoundTripsEntries(): void
    {
        $stash = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');
        $stash->storeMessage(Message::user(new ToolResultBlock('tool-1', 'success', [
            new TextBlock('caption'),
            new ImageBlock('png', ['bytes' => self::RAW_BYTES]),
        ])));
        $stash->storeMessage(new Message(Role::Assistant, [new TextBlock('note')], null, 'msg-2'));

        $snapshot = $stash->takeSnapshot();
        self::assertSame(['msg-2_0', 'tool-1_0', 'tool-1_1'], array_keys($snapshot));
        self::assertSame(
            ['image' => ['format' => 'png', 'source' => ['bytes' => self::RAW_BYTES]]],
            $this->arrayValue($snapshot, 'tool-1_1'),
        );

        $restored = new Stash(new InMemoryStorage(), 'session-1', 'agent-a');
        $restored->loadSnapshot($snapshot);
        self::assertSame(['msg-2_0', 'tool-1_0', 'tool-1_1'], $restored->list());
        self::assertSame(['text' => 'note'], $this->retrieveArray($restored, 'msg-2_0'));
        self::assertSame(['text' => 'caption'], $this->retrieveArray($restored, 'tool-1_0'));
        self::assertSame(
            ['image' => ['format' => 'png', 'source' => ['bytes' => self::RAW_BYTES]]],
            $this->retrieveArray($restored, 'tool-1_1'),
        );
    }

    public function testClearIsAgentScopedAndClearSessionDropsEveryAgentInTheSession(): void
    {
        $storage = new InMemoryStorage();
        $stashA = new Stash($storage, 'session-1', 'agent-a');
        $stashB = new Stash($storage, 'session-1', 'agent-b');
        $stashX = new Stash($storage, 'session-2', 'agent-a');
        $stashA->store('tu-a', 0, '{"text":"a"}');
        $stashB->store('tu-b', 0, '{"text":"b"}');
        $stashX->store('tu-x', 0, '{"text":"x"}');

        $stashA->clear();
        self::assertSame([], $stashA->list());
        self::assertSame(['tu-b_0'], $stashB->list());
        self::assertSame(['tu-x_0'], $stashX->list());

        $stashB->clearSession();
        self::assertSame([], $stashB->list());
        self::assertSame([], $stashA->list());
        self::assertSame(['tu-x_0'], $stashX->list());
    }

    public function testStorageTypeNameIsTheBaseStorageShortName(): void
    {
        self::assertSame(
            'InMemoryStorage',
            (new Stash(new InMemoryStorage(), 'session-1', 'agent-a'))->storageTypeName(),
        );
        $wrapped = new Stash((new InMemoryStorage())->namespace('other'), 'session-1', 'agent-a');
        self::assertSame('NamespacedStorage', $wrapped->storageTypeName());
    }

    /**
     * @return array<string, mixed>
     */
    private function retrieveArray(Stash $stash, string $reference): array
    {
        $value = $stash->retrieve($reference);
        self::assertIsArray($value);

        // Stashed JSON is always an object; list values only appear inside sub-arrays.
        /** @var array<string, mixed> $decoded */
        $decoded = $value;

        return $decoded;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function arrayValue(array $snapshot, string $key): array
    {
        $value = $snapshot[$key] ?? null;
        self::assertIsArray($value);

        /** @var array<string, mixed> $decoded */
        $decoded = $value;

        return $decoded;
    }
}
