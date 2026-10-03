<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Snapshot;
use Strands\Messages\AudioBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Session\SessionCodec;
use Strands\Session\SessionMessage;
use Strands\Support\Json;

final class UpstreamSnapshotCodecTest extends TestCase
{
    public function testPortableSnapshotsRetainModelStateInSessionPreset(): void
    {
        $snapshot = new Snapshot([], ['value' => 'state'], ['response_id' => 'response-123'], 'prompt', '');
        $restored = Snapshot::fromArray($snapshot->forSession()->toStorageArray());
        self::assertSame(['response_id' => 'response-123'], $restored->modelState);
        self::assertContains(Snapshot::FIELD_MODEL_STATE, $restored->fields());
        self::assertSame(['model_state'], Snapshot::resolveFields(include: ['modelState']));
    }

    public function testBinarySessionMessagesRoundTripWithoutLosingTheirIdentifiers(): void
    {
        $message = new Message(Role::User, [new AudioBlock('wav', ['bytes' => "\0\xffaudio"])], [], 'durable');
        $session = SessionMessage::fromMessage($message, 1);
        $json = Json::encode($session->toDict());
        self::assertStringNotContainsString("\xff", $json);
        $restored = SessionMessage::fromDict(Json::decodeObject($json));
        self::assertSame($message->toArray(), $restored->toMessage()->toArray());
        self::assertSame('durable', $restored->message->trackingId);
        self::assertSame(['value' => "\xff"], SessionCodec::decode(SessionCodec::encode(['value' => "\xff"])));
    }

    public function testInvalidBinaryEnvelopeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SessionCodec::decode(['__bytes_encoded__' => true, 'data' => '*invalid*']);
    }
}
