<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\Future;
use Generator;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\HookRegistry;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Middleware\MiddlewareRegistry;
use Strands\Middleware\MiddlewareResult;
use Strands\Middleware\MiddlewareStage;
use Strands\MultiAgent\GraphBuilder;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;

use function Amp\async;

final class FutureCallbacksTest extends TestCase
{
    public function testAnInvokableAsyncHookCanRetryAndPreserveBothAttemptsUsage(): void
    {
        $model = new ScriptedModel([Events::text('discarded'), Events::text('final')]);
        $retry = new class {
            /** @var list<int> */
            public array $attempts = [];

            /** @return Future<null> */
            public function __invoke(object $event): Future
            {
                return async(function () use ($event): null {
                    if ($event instanceof AfterModelCallEvent) {
                        $this->attempts[] = $event->attemptCount;
                        $event->retry = $event->attemptCount === 1;
                    }

                    return null;
                });
            }
        };
        $agent = new Agent(new AgentConfig($model, hooks: [AfterModelCallEvent::class => $retry]));

        $result = $agent->invoke('answer');

        self::assertSame('final', $result->text());
        self::assertSame([1, 2], $retry->attempts);
        self::assertSame(2, $model->calls);
        self::assertSame(10, $result->invocationContext?->usage()->totalTokens());
    }

    public function testHookInterruptsFromAFutureAreDeliveredInRegistrationOrder(): void
    {
        $hooks = new HookRegistry();
        $order = [];
        $interrupt = new Interrupt('review-id', 'review', 'Confirm');
        $hooks->add(\stdClass::class, static function () use ($interrupt, &$order): Future {
            return async(static function () use ($interrupt, &$order): never {
                $order[] = 'future settled';
                throw new InterruptException($interrupt);
            });
        });
        $hooks->add(\stdClass::class, static function () use (&$order): void {
            $order[] = 'next hook';
        });

        self::assertSame([$interrupt], $hooks->dispatch(new \stdClass()));
        self::assertSame(['future settled', 'next hook'], $order);
    }

    public function testGraphAwaitsLifecycleHooksAndUnregistersTheOriginalCallbacks(): void
    {
        $child = new Agent(new AgentConfig(new ScriptedModel([Events::text('done')])));
        $graph = GraphBuilder::create()->addNode('child', $child)->build();
        $callbacks = [];
        $first = $graph->addHook('multiAgentBeforeInvocation', static fn (): never => self::fail('Removed first hook ran.'));
        $second = $graph->addHook('multiAgentBeforeInvocation', static fn (): never => self::fail('Removed second hook ran.'));
        $first();
        $second();
        $graph->addHook('multiAgentBeforeInvocation', static function () use (&$callbacks): Future {
            return async(static function () use (&$callbacks): null {
                $callbacks[] = 'first';
                return null;
            });
        });
        $graph->addHook('multiAgentBeforeInvocation', static function () use (&$callbacks): void {
            $callbacks[] = 'second';
        });
        $first();
        $second();

        self::assertSame('done', $graph->run('run')->text());
        self::assertSame(['first', 'second'], $callbacks);
    }

    public function testInputAndOutputMiddlewareAwaitTransformations(): void
    {
        $middleware = new MiddlewareRegistry();
        $stage = new MiddlewareStage('testTransform');
        $middleware->addMiddleware($stage->input(), static fn (string $input): Future => async(static fn (): string => strtoupper($input)));
        $middleware->addMiddleware($stage->output(), static fn (MiddlewareResult $output): Future => async(static function () use ($output): MiddlewareResult {
            self::assertIsString($output->value);
            return new MiddlewareResult(strtolower($output->value));
        }));
        $stream = $middleware->invoke($stage, 'request', static function (string $value): Generator {
            yield $value;

            return $value . '_DONE';
        });

        self::assertSame(['REQUEST'], iterator_to_array($stream, false));
        self::assertSame('request_done', $stream->getReturn());
    }

    public function testFunctionToolsAwaitValidatedCallsAndReturnTheResolvedContent(): void
    {
        $callbacks = [];
        $tool = FunctionTool::fromCallable(static function (string $query) use (&$callbacks): Future {
            return async(static function () use ($query, &$callbacks): string {
                $callbacks[] = $query;
                return 'result for ' . $query;
            });
        }, 'async_lookup');
        $model = new ScriptedModel([Events::toolUse('async_lookup', 'lookup', '{"query":"item"}'), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool]));

        $result = $agent->invoke('find item');

        self::assertSame('done', $result->text());
        self::assertStringContainsString('result for item', json_encode($result->messages, JSON_THROW_ON_ERROR));
        self::assertSame('error', $agent->callToolResult('async_lookup', [])->status);
        self::assertSame(['item'], $callbacks);
    }
}
