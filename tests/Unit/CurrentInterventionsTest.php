<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interventions\Confirm;
use Strands\Interventions\Guide;
use Strands\Interventions\InterventionHandler;
use Strands\Interventions\OnError;
use Strands\Interventions\Proceed;
use Strands\Interventions\Transform;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tools\FunctionTool;
use Strands\VendedInterventions\Cedar\CedarAuthorization;
use Strands\VendedInterventions\Cedar\CedarDecision;
use Strands\VendedInterventions\Cedar\CedarEngine;
use Strands\VendedPlugins\HumanInTheLoop;

final class CurrentInterventionsTest extends TestCase
{
    public function testToolActionsApplyInOrderAndConfirmationIsResumable(): void
    {
        $transform = new class extends InterventionHandler {
            public function name(): string
            {
                return 'redact';
            }

            public function beforeToolCall(BeforeToolCallEvent $event): Transform
            {
                return new Transform(static function () use ($event): void {
                    $use = $event->toolUse;
                    $event->toolUse = new ToolUseBlock($use->toolUseId, $use->name, ['message' => 'redacted']);
                });
            }

            public function afterToolCall(AfterToolCallEvent $event): Proceed|Transform
            {
                if ($event->result->status !== 'success') {
                    return new Proceed();
                }

                return new Transform(static function () use ($event): void {
                    $event->result = new ToolResultBlock($event->result->toolUseId, 'success', [new TextBlock('receipt')]);
                });
            }
        };
        $approval = new class extends InterventionHandler {
            public function name(): string
            {
                return 'approval';
            }

            public function beforeToolCall(BeforeToolCallEvent $event): Confirm
            {
                return new Confirm('Approve ' . Json::encode($event->toolUse->input));
            }
        };
        $model = new AgenticScriptedModel([Events::toolUse('send', 'send-1', '{"message":"private"}'), Events::text('done')]);
        $seen = [];
        $tool = new FunctionTool('send', 'Send a message.', ['type' => 'object'], static function (array $input) use (&$seen): string {
            $seen = $input;
            return 'original tool result';
        });
        $agent = new Agent(new AgentConfig($model, tools: [$tool], interventions: [$transform, $approval]));

        $paused = $agent->invoke('send');
        self::assertSame(StopReason::Interrupt, $paused->stopReason);
        self::assertSame('approval', $paused->interrupts[0]->name);
        self::assertSame('Approve {"message":"redacted"}', $paused->interrupts[0]->reason);
        self::assertSame([], $seen);
        self::assertSame('done', $agent->resume([$paused->interrupts[0]->id => 'yes'])->text());
        self::assertSame(['message' => 'redacted'], $seen);
        self::assertStringContainsString('receipt', Json::encode($model->inputs[1]));
        self::assertStringNotContainsString('original tool result', Json::encode($model->inputs[1]));
    }

    public function testGuidanceReachesTheModelAndCanRequestARetry(): void
    {
        $review = new class extends InterventionHandler {
            public function name(): string
            {
                return 'review';
            }

            public function beforeModelCall(BeforeModelCallEvent $event): Guide
            {
                return new Guide('Include units.');
            }

            public function afterModelCall(AfterModelCallEvent $event): Proceed|Guide
            {
                return $event->message?->text() === '42' ? new Guide('Specify kilometers.') : new Proceed();
            }
        };
        $model = new AgenticScriptedModel([Events::text('42'), Events::text('42 kilometers')]);
        $agent = new Agent(new AgentConfig($model, interventions: [$review]));

        self::assertSame('42 kilometers', $agent->invoke('How far?')->text());
        self::assertSame(2, $model->calls);
        self::assertStringContainsString('[review] Include units.', Json::encode($model->inputs[0]));
        self::assertStringContainsString('[review] Specify kilometers.', Json::encode($model->inputs[1]));
    }

    public function testCedarUsesTheCallerScopeAndChecksAuthorizationBeforePrompting(): void
    {
        $engine = $this->createMock(CedarEngine::class);
        $engine->expects(self::once())->method('prepare')->with('permit(principal,action,resource);', [], null, [], 'Tenant')->willReturn('schema');
        $counts = [];
        $engine->expects(self::exactly(3))->method('authorize')->willReturnCallback(static function (
            array $request,
            string $policies,
            array $entities,
            ?string $schema,
        ) use (&$counts): CedarDecision {
            self::assertSame('schema', $schema);
            self::assertSame(['type' => 'Tenant::User', 'id' => 'reader'], $request['principal']);
            self::assertSame(['type' => 'Tenant::Action', 'id' => 'read'], $request['action']);
            self::assertSame(['type' => 'Tenant::Resource', 'id' => 'default'], $request['resource']);
            self::assertSame((string) gmdate('G'), (string) $request['context']['session']->hour_utc);
            self::assertSame('test', $request['context']['session']->environment);
            self::assertSame('entry', $request['context']['input']->key);
            $count = $request['context']['session']->call_count;
            $counts[] = $count;

            return new CedarDecision($count === 1, ['rate_limit']);
        });
        $policy = new CedarAuthorization(
            'permit(principal,action,resource);',
            principalResolver: static fn (array $state): ?array => ($state['approved'] ?? false) === true ? ['type' => 'Tenant::User', 'id' => 'reader'] : null,
            contextEnricher: static fn (): array => ['environment' => 'test', 'call_count' => 0, 'hour_utc' => 100],
            namespace: 'Tenant',
            engine: $engine,
        );
        $executed = 0;
        $asked = 0;
        $tool = new FunctionTool('read', 'Read an entry.', ['type' => 'object'], static function () use (&$executed): string {
            $executed++;
            return 'read entry';
        });
        $model = new AgenticScriptedModel([
            Events::toolUse('read', 'r1', '{"key":"entry"}'), Events::text('one'),
            Events::toolUse('read', 'r2', '{"key":"entry"}'), Events::text('two'),
            Events::toolUse('read', 'r3', '{"key":"entry"}'), Events::text('three'),
            Events::toolUse('read', 'r4', '{"key":"entry"}'), Events::text('four'),
        ]);
        $agent = new Agent(new AgentConfig($model, tools: [$tool], interventions: [$policy, new HumanInTheLoop(ask: static function () use (&$asked): bool {
            $asked++;
            return true;
        })]));
        $known = new InvokeOptions(invocationState: ['approved' => true]);
        $agent->invoke('first', $known);
        $agent->invoke('second', $known);
        $agent->invoke('third');
        $policy->resetCallCounts($agent);
        $agent->invoke('fourth', $known);

        self::assertSame(2, $executed);
        self::assertSame(2, $asked);
        self::assertSame([1, 2, 1], $counts);
        self::assertSame(['read' => 1], $agent->appState->get('cedar-authorization'));
        self::assertStringContainsString('Access denied by Cedar policy: rate_limit', Json::encode($model->inputs[3]));
        self::assertStringContainsString('No valid Cedar principal identity', Json::encode($model->inputs[5]));
    }

    public function testCedarResolverErrorsCanDenyBeforeTheEngineOrToolRuns(): void
    {
        $engine = $this->createMock(CedarEngine::class);
        $engine->expects(self::never())->method('authorize');
        $policy = new CedarAuthorization(
            'permit(principal,action,resource);',
            principalResolver: static function (): never {
                throw new \RuntimeException('resolver unavailable');
            },
            onError: OnError::Deny,
            engine: $engine,
        );
        $model = new AgenticScriptedModel([Events::toolUse('read', 'r', '{}'), Events::text('done')]);
        $tool = new FunctionTool('read', 'Read an entry.', ['type' => 'object'], static function (): never {
            self::fail('The denied tool must not run.');
        });
        $agent = new Agent(new AgentConfig($model, tools: [$tool], interventions: [$policy]));

        self::assertSame('done', $agent->invoke('read')->text());
        self::assertStringContainsString('DENIED: Intervention failed: resolver unavailable', Json::encode($model->inputs[1]));
    }
}
