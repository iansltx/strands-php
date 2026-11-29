<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\Cancellation;
use PHPUnit\Framework\TestCase;
use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\Models\BidiModel;
use Strands\Bidi\Types\BidiTextDeltaEvent;
use Strands\Bidi\Types\BidiTextStartEvent;
use Strands\Bidi\Types\BidiTextStopEvent;
use Strands\Messages\Message;
use Strands\Session\SaveLatestStrategy;
use Strands\Session\SnapshotSessionManager;
use Strands\Storage\InMemoryStorage;

final class CurrentBidiSessionTest extends TestCase
{
    public function testMessageStrategyPersistsBothUserInputAndCompletedOutput(): void
    {
        $storage = new InMemoryStorage();
        $manager = new SnapshotSessionManager('bidi-session', saveLatestOn: SaveLatestStrategy::Message);
        $model = $this->createStub(BidiModel::class);
        $model->method('receive')->willReturnCallback(static function (): iterable {
            yield new BidiTextStartEvent('response');
            yield new BidiTextDeltaEvent('Hello again', 'response');
            yield new BidiTextStopEvent('response');
        });
        $first = new BidiAgent($model, id: 'runner', storage: $storage, sessionManager: $manager);
        $first->start();
        $first->send('Hello');
        self::assertSame('Hello', $manager->load('bidi-session', '__latest__')->messages[0]->text());
        iterator_to_array($first->receive());
        self::assertSame('Hello again', $manager->load('bidi-session', '__latest__')->messages[1]->text());
        $first->stop();

        $resumed = $this->createMock(BidiModel::class);
        $resumed->expects(self::once())->method('start')->willReturnCallback(static function (
            ?string $prompt,
            array $tools,
            array $messages,
            ?Cancellation $cancellation,
        ): void {
            self::assertSame(['Hello', 'Hello again'], array_map(static fn (Message $message): string => $message->text(), $messages));
        });
        $again = new BidiAgent($resumed, id: 'runner', storage: $storage, sessionManager: new SnapshotSessionManager('bidi-session'));
        self::assertSame('bidi-session', $again->sessionId());
        $again->start();
        $again->stop();
    }

    public function testTriggerWritesAnImmutableSnapshotWhenTheConnectionStops(): void
    {
        $model = $this->createStub(BidiModel::class);
        $manager = new SnapshotSessionManager('triggered', new InMemoryStorage(), SaveLatestStrategy::Trigger);
        $agent = new BidiAgent(
            $model,
            sessionManager: $manager,
            snapshotTrigger: static fn (BidiAgent $agent): bool => $agent->appState->get('reviewed') === true,
        );
        $agent->appState->set('reviewed', true);
        $agent->start();
        $agent->send('Record this');
        self::assertNull($manager->loadLatest('triggered'));
        $agent->stop();

        $ids = $manager->listSnapshotIds($agent);
        self::assertCount(1, $ids);
        self::assertSame('Record this', $manager->load('triggered', $ids[0])->messages[0]->text());
        self::assertTrue($manager->load('triggered', '__latest__')->appState['reviewed']);
    }
}
