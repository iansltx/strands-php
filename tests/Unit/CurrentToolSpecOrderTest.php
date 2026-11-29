<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolRegistry;

final class CurrentToolSpecOrderTest extends TestCase
{
    public function testSortAffectsSpecsWhileRegisteredToolsKeepTheirOrder(): void
    {
        $tools = [self::tool('zeta'), self::tool('alpha'), self::tool('Mike')];
        $usual = new ToolRegistry($tools);
        $sorted = new ToolRegistry($tools, sortToolSpecs: true);

        self::assertSame(['zeta', 'alpha', 'Mike'], array_column($usual->specs(), 'name'));
        self::assertSame(['Mike', 'alpha', 'zeta'], array_column($sorted->getAllToolSpecs(), 'name'));
        self::assertSame($tools, $sorted->all());
    }

    public function testModelSeesSortedToolsAndNewRegistrationsOnTheNextTurn(): void
    {
        $zeta = new FunctionTool(
            'zeta',
            'Register the beta tool.',
            ['type' => 'object'],
            static function (array $input, ToolContext $context): string {
                $context->agent->toolRegistry()->add(self::tool('beta'));
                return 'added';
            },
        );
        $model = new AgenticScriptedModel([Events::toolUse('zeta', 'register', '{}'), Events::text('done')]);
        $agent = new Agent(new AgentConfig($model, tools: [$zeta, self::tool('alpha'), self::tool('Mike')], sortTools: true));

        self::assertSame('done', $agent->invoke('start')->text());

        self::assertSame(['Mike', 'alpha', 'zeta'], array_column($model->options[0]->toolSpecs ?? [], 'name'));
        self::assertSame(['Mike', 'alpha', 'beta', 'zeta'], array_column($model->options[1]->toolSpecs ?? [], 'name'));
        self::assertSame(['zeta', 'alpha', 'Mike', 'beta'], array_map(
            static fn (Tool $tool): string => $tool->name(),
            $agent->toolRegistry()->all(),
        ));

        $agent->invoke('override', new InvokeOptions(tools: [self::tool('yankee'), self::tool('charlie')]));
        self::assertSame(['charlie', 'yankee'], array_column($model->options[2]->toolSpecs ?? [], 'name'));
    }

    private static function tool(string $name): FunctionTool
    {
        return FunctionTool::fromCallable(static fn (): string => 'ok', $name);
    }
}
