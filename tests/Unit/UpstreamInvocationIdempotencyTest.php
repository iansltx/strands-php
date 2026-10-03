<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\ConcurrentInvocationMode;
use Strands\Agent\InflightInvocation;
use Strands\Agent\InvocationConcurrency;
use Strands\Agent\InvokeOptions;
use Strands\Exceptions\ConcurrentInvocationException;
use Strands\Exceptions\IdempotencyAbortedException;
use Strands\Models\Model;
use Strands\Models\StreamOptions;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;

final class UpstreamInvocationIdempotencyTest extends TestCase
{
    public function testThrowModeRejectsAnInflightDuplicateToken(): void
    {
        $model = new ScriptedModel([
            Events::toolUse('ping', 'tool-1', '{}'),
            Events::text('done'),
        ]);
        $caught = null;
        $agent = null;
        $agent = new Agent(new AgentConfig(
            model: $model,
            tools: [$this->nestedTool($agent, 'abc', $caught)],
        ));

        $result = $agent->invoke('go', new InvokeOptions(idempotencyToken: 'abc'));

        self::assertSame('done', $result->text());
        self::assertSame(ConcurrentInvocationException::class, $caught);
        self::assertSame(2, $model->calls);
    }

    public function testADifferentTokenWhileInflightThrows(): void
    {
        $model = new ScriptedModel([
            Events::toolUse('ping', 'tool-1', '{}'),
            Events::text('done'),
        ]);
        $caught = null;
        $agent = null;
        $agent = new Agent(new AgentConfig(
            model: $model,
            tools: [$this->nestedTool($agent, 'def', $caught)],
        ));

        $agent->invoke('go', new InvokeOptions(idempotencyToken: 'abc'));

        self::assertSame(ConcurrentInvocationException::class, $caught);
        self::assertSame(2, $model->calls);
    }

    public function testUnsafeReentrantRunsBothInvocations(): void
    {
        $model = new ScriptedModel([
            Events::toolUse('ping', 'tool-1', '{}'),
            Events::text('inner'),
            Events::text('outer'),
        ]);
        $nested = null;
        $agent = null;
        $agent = new Agent(new AgentConfig(
            model: $model,
            tools: [$this->nestedTool($agent, 'abc', $nested, true)],
            concurrentInvocationMode: ConcurrentInvocationMode::UnsafeReentrant,
        ));

        $result = $agent->invoke('go', new InvokeOptions(idempotencyToken: 'abc'));

        self::assertSame('outer', $result->text());
        self::assertInstanceOf(\Strands\Agent\AgentResult::class, $nested);
        self::assertSame('inner', $nested->text());
        self::assertSame(3, $model->calls);
        self::assertSame(ConcurrentInvocationMode::UnsafeReentrant, $agent->concurrentInvocationMode());
    }

    public function testTheSameTokenIsFreshAfterCompletion(): void
    {
        $model = new ScriptedModel([Events::text('one'), Events::text('two')]);
        $agent = new Agent(new AgentConfig($model));

        $first = $agent->invoke('go', new InvokeOptions(idempotencyToken: 'abc'));
        $second = $agent->invoke('go', new InvokeOptions(idempotencyToken: 'abc'));

        self::assertSame('one', $first->text());
        self::assertSame('two', $second->text());
        self::assertSame(ConcurrentInvocationMode::Throw, $agent->concurrentInvocationMode());
    }

    public function testAFailedInvocationReleasesTheLock(): void
    {
        $model = new class extends Model {
            public int $calls = 0;

            public function __construct()
            {
                parent::__construct();
            }

            public function stream(array $messages, ?StreamOptions $options = null): iterable
            {
                $this->calls++;
                throw new \RuntimeException('Simulated model failure');
            }
        };
        $agent = new Agent(new AgentConfig($model));

        try {
            $agent->invoke('go');
            self::fail('The first invocation should fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Simulated model failure', $exception->getMessage());
        }

        try {
            $agent->invoke('go');
            self::fail('The second invocation should fail in the model.');
        } catch (ConcurrentInvocationException $exception) {
            self::fail('The invocation lock was not released.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Simulated model failure', $exception->getMessage());
        }

        self::assertSame(2, $model->calls);
    }

    public function testRecordedDirectToolCallsFollowTheInvocationLock(): void
    {
        $blocked = null;
        $agent = null;
        $agent = new Agent(new AgentConfig(
            model: new ScriptedModel([
                Events::toolUse('ping', 'tool-1', '{}'),
                Events::text('done'),
            ]),
            tools: [
                new FunctionTool('ping', 'Ping.', ['type' => 'object'], static function () use (&$agent, &$blocked): string {
                    try {
                        $agent?->callTool('other', [], true);
                        $blocked = 'ran';
                    } catch (ConcurrentInvocationException $exception) {
                        $blocked = $exception->getMessage();
                    }

                    return 'pong';
                }),
                new FunctionTool('other', 'Other.', ['type' => 'object'], static fn (): string => 'ok'),
            ],
        ));

        $agent->invoke('go');

        self::assertIsString($blocked);
        self::assertStringContainsString('record: false', $blocked);
    }

    public function testControllerSettlesDuplicatesAndClearsTheSlot(): void
    {
        $controller = new InvocationConcurrency(ConcurrentInvocationMode::Throw);
        $first = $controller->begin('abc');
        $duplicate = $controller->begin('abc');
        $other = $controller->begin('def');

        self::assertNull($first->waitingOn);
        self::assertSame('abc', $first->registeredToken);
        self::assertTrue($first->lockAcquired);
        self::assertInstanceOf(InflightInvocation::class, $duplicate->waitingOn);
        self::assertFalse($duplicate->lockAcquired);
        self::assertFalse($other->lockAcquired);
        self::assertNull($other->registeredToken);

        $result = (new Agent(new AgentConfig(new ScriptedModel([Events::text('cached')]))))->invoke('go');
        $controller->complete($first->registeredToken, $result);
        $controller->complete($first->registeredToken, error: new \RuntimeException('late'));
        self::assertTrue($duplicate->waitingOn->settled());
        self::assertSame($result, $duplicate->waitingOn->result);
        self::assertNull($duplicate->waitingOn->error);

        $controller->releaseLock();
        $again = $controller->begin('abc');
        self::assertSame('abc', $again->registeredToken);
        self::assertTrue($again->lockAcquired);

        $waiting = $controller->begin('abc');
        $controller->complete($again->registeredToken);
        self::assertInstanceOf(IdempotencyAbortedException::class, $waiting->waitingOn?->error);
    }

    public function testUnsafeReentrantIgnoresTokensAndTheLock(): void
    {
        $controller = new InvocationConcurrency(ConcurrentInvocationMode::UnsafeReentrant);
        $first = $controller->begin('abc');
        $second = $controller->begin('abc');

        self::assertNull($first->registeredToken);
        self::assertTrue($first->lockAcquired);
        self::assertNull($second->registeredToken);
        self::assertTrue($second->lockAcquired);
        self::assertTrue($controller->tryAcquireLock());
    }

    /** @param Agent|null $agent */
    private function nestedTool(?Agent &$agent, string $token, mixed &$caught, bool $keepResult = false): FunctionTool
    {
        return new FunctionTool(
            'ping',
            'Ping.',
            ['type' => 'object'],
            static function () use (&$agent, $token, &$caught, $keepResult): string {
                try {
                    $result = $agent?->invoke('inner', new InvokeOptions(idempotencyToken: $token));
                    $caught = $keepResult ? $result : 'ran';
                } catch (ConcurrentInvocationException $exception) {
                    $caught = $exception::class;
                }

                return 'pong';
            },
        );
    }
}
