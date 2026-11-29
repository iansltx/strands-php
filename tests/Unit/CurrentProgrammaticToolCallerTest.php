<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\Cancellation;
use Amp\NullCancellation;
use PHPUnit\Framework\TestCase;
use Strands\Agent\InvokeOptions;
use Strands\Exceptions\ToolException;
use Strands\Harness\Config;
use Strands\Harness\Harness;
use Strands\Harness\Tools\ProgrammaticRuntime;
use Strands\Harness\Tools\ProgrammaticToolCaller;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\JsonBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Middleware\ExecuteToolContext;
use Strands\Middleware\MiddlewareStages;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;

final class CurrentProgrammaticToolCallerTest extends TestCase
{
    public function testHarnessProgrammaticCallsUseHooksMiddlewareAndAnIsolatedInvocationState(): void
    {
        $phase = [];
        $lookup = new FunctionTool('data-source', 'Lookup a number.', [
            'type' => 'object', 'properties' => ['key' => ['type' => 'integer']], 'required' => ['key'],
        ], static function (array $input, ToolContext $context) use (&$phase): JsonBlock {
            self::assertSame('caller', $context->invocationState->get('principal'));
            self::assertNotNull($context->invocationContext);
            $context->invocationState->set('child', 'stored inside this call');
            $phase[] = 'execute';

            return new JsonBlock(['number' => $input['key'] + 1, 'private' => 'not forwarded']);
        });
        $runtime = $this->createMock(ProgrammaticRuntime::class);
        $runtime->expects(self::once())->method('run')->willReturnCallback(static function (
            string $code,
            array $tools,
            \Closure $invoke,
            ?Cancellation $cancellation,
        ): string {
            self::assertSame('print(await data_source(key=3))', $code);
            self::assertSame(['data_source'], $tools);
            $data = $invoke('data_source', ['key' => 3], $cancellation ?? new NullCancellation());
            self::assertSame(['number' => 8], $data);

            return (string) $data['number'];
        });
        $model = new AgenticScriptedModel([
            Events::toolUse(ProgrammaticToolCaller::NAME, 'outer', '{"code":"print(await data_source(key=3))"}'),
            Events::text('finished'),
        ]);
        $agent = Harness::create(Config::define([
            'builtinTools' => ['*' => false, ProgrammaticToolCaller::NAME => ['allowedTools' => ['data-source', 'other_caller']]],
            'builtinPlugins' => [], 'session' => false, 'contextManager' => false, 'skills' => false, 'memory' => false,
        ]), $model, tools: [$lookup, new ProgrammaticToolCaller(name: 'other_caller')], programmaticRuntime: $runtime);
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event) use (&$phase): void {
            if ($event instanceof BeforeToolCallEvent && $event->toolUse->name === 'data-source') {
                $phase[] = 'authorize';
                self::assertSame('caller', $event->invocationState?->get('principal'));
            }
        });
        $agent->addMiddleware(MiddlewareStages::executeTool()->input(), static function (mixed $event) use (&$phase): ExecuteToolContext {
            self::assertInstanceOf(ExecuteToolContext::class, $event);
            if ($event->toolUse->name === 'data-source') {
                $phase[] = 'middleware';
            }

            return $event;
        });
        $agent->addHook(AfterToolCallEvent::class, static function (object $event) use (&$phase): void {
            if ($event instanceof AfterToolCallEvent && $event->toolUse->name === 'data-source') {
                self::assertSame(['number' => 4, 'private' => 'not forwarded'], $event->result->content[0]->toArray()['json']);
                $event->result = new ToolResultBlock($event->toolUse->toolUseId, 'success', [new JsonBlock(['number' => 8])]);
                $phase[] = 'after';
            }
        });

        $result = $agent->invoke('Transform the number.', new InvokeOptions(invocationState: ['principal' => 'caller']));
        self::assertSame(['authorize', 'middleware', 'execute', 'after'], $phase);
        self::assertSame(['principal' => 'caller'], $result->invocationState);
        self::assertSame('finished', $result->text());
        self::assertStringContainsString('"text":"8"', Json::encode($model->inputs[1]));
        self::assertStringNotContainsString('not forwarded', Json::encode($model->inputs[1]));
        self::assertStringNotContainsString('programmatic-', Json::encode($agent->messages()));
    }

    public function testProgrammaticCallsCannotExecuteAnUnlistedOrApprovalGatedTool(): void
    {
        $runtime = $this->createMock(ProgrammaticRuntime::class);
        $runtime->expects(self::once())->method('run')->willReturnCallback(static function (
            string $code,
            array $tools,
            \Closure $invoke,
        ): string {
            self::assertSame(['confirm'], $tools);
            foreach (['unlisted', 'confirm'] as $tool) {
                try {
                    $invoke($tool, [], new NullCancellation());
                    self::fail('Expected execution to be refused.');
                } catch (ToolException $error) {
                    self::assertStringContainsString($tool === 'confirm' ? 'requires approval' : 'was not exposed', $error->getMessage());
                }
            }

            return 'policy checked';
        });
        $callback = static function (): never {
            self::fail('A gated tool callback must not execute.');
        };
        $model = new AgenticScriptedModel([
            Events::toolUse(ProgrammaticToolCaller::NAME, 'outer', '{"code":"check"}'), Events::text('finished'),
        ]);
        $agent = Harness::create(Config::define([
            'builtinTools' => ['*' => false, ProgrammaticToolCaller::NAME => ['allowedTools' => ['confirm']]],
            'builtinPlugins' => [], 'session' => false, 'contextManager' => false, 'skills' => false, 'memory' => false,
        ]), $model, tools: [
            new FunctionTool('confirm', 'Needs approval.', ['type' => 'object'], $callback),
            new FunctionTool('unlisted', 'Outside policy.', ['type' => 'object'], $callback),
        ], programmaticRuntime: $runtime);
        $agent->addHook(BeforeToolCallEvent::class, static function (object $event): void {
            if ($event instanceof BeforeToolCallEvent && $event->toolUse->name === 'confirm') {
                throw new InterruptException(new Interrupt('confirm', 'confirm'));
            }
        });

        self::assertSame('finished', $agent->invoke('Check the policy.')->text());
        self::assertSame([], $agent->interrupts());
    }
}
