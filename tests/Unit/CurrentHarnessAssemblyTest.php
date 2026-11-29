<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use PHPUnit\Framework\TestCase;
use Strands\Harness\Config;
use Strands\Harness\Harness;
use Strands\Harness\ModelResolver;
use Strands\Messages\StopReason;
use Strands\Models\AnthropicModel;
use Strands\Models\CacheConfig;
use Strands\Models\OpenAIResponsesModel;
use Strands\Sandbox\Sandbox;
use Strands\Storage\InMemoryStorage;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\Tool;

final class CurrentHarnessAssemblyTest extends TestCase
{
    public function testHarnessAssemblesSelectedToolsAndAnExecutableAgent(): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $sandbox->expects(self::once())->method('readText')->with('/workspace/readme.txt')->willReturn('Hello');
        $model = new AgenticScriptedModel([
            Events::toolUse('read', 'readme', '{"path":"/workspace/readme.txt"}'),
            Events::text('Finished'),
        ]);
        $agent = Harness::create(Config::define([
            'name' => 'File agent',
            'instructions' => 'Keep answers brief.',
            'builtinTools' => ['read', 'write', 'edit'],
            'builtinPlugins' => ['todos'],
            'session' => false,
            'skills' => false,
            'memory' => false,
            'contextManager' => false,
        ]), $model, sandbox: $sandbox);

        self::assertSame('File agent', $agent->name());
        self::assertSame($model, $agent->model());
        self::assertSame(['read', 'write', 'edit', 'todo_write', 'manage_background_task'], array_map(
            static fn(Tool $tool): string => $tool->name(),
            $agent->toolRegistry()->all(),
        ));
        self::assertSame('Finished', $agent->invoke('Read the file')->text());
        $prompt = $model->options[0]?->systemPrompt;
        self::assertIsString($prompt);
        self::assertStringContainsString('Keep answers brief.', $prompt);
        self::assertNull($agent->sessionManager());
        self::assertNull($agent->memoryManager());
    }

    public function testHarnessRestoresTheExplicitSessionThroughTheNormalEntryPoint(): void
    {
        $storage = new InMemoryStorage();
        $config = Config::define([
            'session' => ['id' => ' Review/One '],
            'builtinTools' => [],
            'builtinPlugins' => [],
            'memory' => false,
            'skills' => false,
        ]);
        $first = Harness::create($config, new ScriptedModel([Events::text('first reply')]), storage: $storage);
        self::assertSame('review-one', $first->sessionId());
        $first->invoke('first question');

        $model = new AgenticScriptedModel([Events::text('second reply')]);
        $again = Harness::create($config, $model, storage: $storage);
        self::assertSame('review-one', $again->sessionId());
        self::assertSame('second reply', $again->invoke('second question')->text());
        self::assertSame('first question', $model->inputs[0][0]->text());
        self::assertSame('first reply', $model->inputs[0][1]->text());
    }

    public function testAskInterventionGatesBuiltInToolCalls(): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $sandbox->expects(self::never())->method('writeText');
        $model = new ScriptedModel([
            Events::toolUse('write', 'write-1', '{"path":"/workspace/output","content":"test"}'),
        ]);
        $agent = Harness::create(Config::define([
            'builtinTools' => ['write'],
            'builtinPlugins' => [],
            'interventions' => 'ask',
            'session' => false,
            'skills' => false,
            'memory' => false,
            'contextManager' => false,
        ]), $model, sandbox: $sandbox);

        $result = $agent->invoke('write the file');
        self::assertSame(StopReason::Interrupt, $result->stopReason);
        self::assertCount(1, $result->interrupts);
    }

    public function testSubagentsRunInTheBackgroundWhenExplicitlyExcludedFromModelSelection(): void
    {
        $model = new AgenticScriptedModel([
            Events::toolUse('subagent', 'child', '{"task":"check"}'),
            Events::text('child answer'),
            Events::text('parent answer'),
        ]);
        $agent = Harness::create(Config::define([
            'builtinTools' => ['subagent'],
            'builtinPlugins' => [],
            'session' => false,
            'skills' => false,
            'memory' => false,
            'contextManager' => false,
            'agentConfig' => ['backgroundTasks' => ['never' => ['*', 'subagent'], 'manageToolName' => 'manage_work']],
        ]), $model);

        self::assertSame('parent answer', $agent->invoke('delegate')->text());
        self::assertNotNull($agent->backgroundTaskManager());
        self::assertStringNotContainsString('_background_execution', Json::encode($model->options[0]->toolSpecs ?? []));
        self::assertStringContainsString('Background task dispatched', Json::encode($agent->messages()));
        self::assertStringContainsString('manage_work', Json::encode($agent->messages()));
        self::assertStringContainsString('child answer', Json::encode($agent->messages()));
    }

    public function testHarnessResolvesAnExplicitContextPipeline(): void
    {
        $agent = Harness::create(Config::define([
            'contextManager' => ['strategies' => ['large_tool_offloading'], 'archive' => false],
            'builtinTools' => [],
            'builtinPlugins' => [],
            'memory' => false,
            'session' => false,
            'skills' => false,
        ]), new ScriptedModel([Events::text('done')]));

        self::assertSame('custom', $agent->contextManager()?->preset());
        self::assertSame('done', $agent->invoke('go')->text());
    }

    public function testModelResolutionUsesSharedDefaultsAndMantleSearch(): void
    {
        $claude = ModelResolver::resolve();
        self::assertInstanceOf(AnthropicModel::class, $claude);
        self::assertSame('global.anthropic.claude-opus-5-5', $claude->modelId());
        self::assertInstanceOf(CacheConfig::class, $claude->getConfig()['cacheConfig']);
        self::assertSame('adaptive', $claude->getConfig()['params']['thinking']['type']);

        $mantle = ModelResolver::resolve(
            'bedrock-mantle/openai.gpt-6.1-sol',
            effort: 'off',
            webSearch: true,
            caching: false,
            client: new Client(['handler' => new MockHandler()]),
        );
        self::assertInstanceOf(OpenAIResponsesModel::class, $mantle);
        self::assertSame('none', $mantle->getConfig()['params']['reasoning']['effort']);
        self::assertSame([['type' => 'web_search', 'external_web_access' => true]], $mantle->getConfig()['params']['tools']);
        self::assertArrayNotHasKey('cacheConfig', $mantle->getConfig());
    }

    public function testInvalidModelEffortFailsBeforeOpeningAProvider(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ModelResolver::resolve('bedrock/amazon.nova-2-lite-v1:0', effort: 'max');
    }

    public function testHarnessResolvesTransportForOverlappingModelAndToolWork(): void
    {
        $agent = Harness::create(Config::define([
            'model' => 'ollama/test',
            'session' => false,
            'memory' => false,
            'skills' => false,
            'builtinTools' => [],
        ]));

        self::assertTrue($agent->model()->getConfig()['cooperativeHttp']);
    }
}
