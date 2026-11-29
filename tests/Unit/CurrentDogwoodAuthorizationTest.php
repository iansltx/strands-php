<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interventions\OnError;
use Strands\Interventions\Proceed;
use Strands\Messages\StopReason;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tools\FunctionTool;
use Strands\VendedInterventions\Dogwood\DogwoodAuthorization;
use Strands\VendedInterventions\Dogwood\DogwoodEngine;
use Strands\VendedPlugins\HumanInTheLoop;

final class CurrentDogwoodAuthorizationTest extends TestCase
{
    public function testAnAllowedRequestRecordsTheRealToolOutcomeAfterApprovalResume(): void
    {
        $engine = $this->createMock(DogwoodEngine::class);
        $engine->expects(self::once())->method('initialize')->with('policy', 'action schema', [], [], null, true)->willReturn([
            'principalType' => 'User', 'actions' => ['search'], 'enrichedActions' => ['search'],
        ]);
        $principal = ['type' => 'User', 'id' => 'alice'];
        $input = ['query' => 'paper'];
        $engine->expects(self::once())->method('decide')->with('search', $principal, $input, ['team' => 'research'])->willReturn(null);
        $engine->expects(self::once())->method('record')->with('search', $principal, $input, true);
        $policy = new DogwoodAuthorization(
            'policy',
            actionSchema: 'action schema',
            principalResolver: static fn (array $state): ?array => is_string($state['user'] ?? null) ? ['type' => 'User', 'id' => $state['user']] : null,
            contextEnricher: static fn (array $context): array => ['team' => $context['invocationState']['team']],
            engine: $engine,
        );
        $model = new AgenticScriptedModel([Events::toolUse('search', 'search-1', '{"query":"paper"}'), Events::text('complete')]);
        $calls = 0;
        $tool = new FunctionTool('search', 'Search the index.', ['type' => 'object'], static function () use (&$calls): string {
            $calls++;
            return 'paper found';
        });
        $agent = new Agent(new AgentConfig($model, tools: [$tool], interventions: [$policy, new HumanInTheLoop()]));
        $result = $agent->invoke('search', new InvokeOptions(invocationState: ['user' => 'alice', 'team' => 'research']));
        self::assertSame(StopReason::Interrupt, $result->stopReason);
        self::assertSame(0, $calls);
        self::assertSame('complete', $agent->resume([$result->interrupts[0]->id => true])->text());
        self::assertSame(1, $calls);
    }

    public function testAnEngineFailureDeniesEvenWhenCallbackErrorsMayProceed(): void
    {
        $engine = $this->createMock(DogwoodEngine::class);
        $engine->method('initialize')->willReturn(['principalType' => 'User', 'actions' => ['search'], 'enrichedActions' => []]);
        $engine->expects(self::once())->method('decide')->willThrowException(new \RuntimeException('Engine unavailable.'));
        $engine->expects(self::never())->method('record');
        $tool = new FunctionTool('search', 'Search the index.', ['type' => 'object'], static function (): never {
            self::fail('The denied tool must not run.');
        });
        $model = new AgenticScriptedModel([Events::toolUse('search', 'search-1', '{}'), Events::text('complete')]);
        $policy = new DogwoodAuthorization('policy', [$tool->spec()], onError: OnError::Proceed, engine: $engine);
        $agent = new Agent(new AgentConfig($model, tools: [$tool], interventions: [$policy]));

        self::assertSame('complete', $agent->invoke('search')->text());
        self::assertStringContainsString('Dogwood could not decide: Engine unavailable.', Json::encode($model->inputs[1]));
    }

    public function testResetDiscardsPendingOutcomes(): void
    {
        $engine = $this->createMock(DogwoodEngine::class);
        $engine->method('initialize')->willReturn(['principalType' => 'User', 'actions' => ['search'], 'enrichedActions' => []]);
        $engine->expects(self::once())->method('decide')->willReturn(null);
        $engine->expects(self::once())->method('reset');
        $engine->expects(self::never())->method('record');
        $tool = new FunctionTool('search', 'Search the index.', ['type' => 'object'], static fn (): string => 'found');
        $policy = new DogwoodAuthorization('policy', [$tool->spec()], engine: $engine);
        $agent = new Agent(new AgentConfig(new AgenticScriptedModel([]), tools: [$tool]));
        $call = new ToolUseBlock('search', 'search-1', []);

        self::assertInstanceOf(Proceed::class, $policy->beforeToolCall(new BeforeToolCallEvent($agent, $call, $tool)));
        $policy->reset();
        $policy->afterToolCall(new AfterToolCallEvent($agent, $call, new ToolResultBlock('search-1', 'success', []), $tool));
    }
}
