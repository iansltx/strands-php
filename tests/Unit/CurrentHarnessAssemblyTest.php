<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\ConcurrentInvocationMode;
use Strands\ContextManager\ContextManager;
use Strands\Harness\Config;
use Strands\Harness\ConfigValidationException;
use Strands\Harness\Harness;
use Strands\Harness\ModelResolver;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Memory\MemoryManager;
use Strands\Memory\MemoryStore;
use Strands\Memory\MemoryStoreConfig;
use Strands\Memory\SearchOptions;
use Strands\Messages\CachePointBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockModel;
use Strands\Models\CacheConfig;
use Strands\Models\OpenAIResponsesModel;
use Strands\Models\Routing\ModelRouter;
use Strands\Sandbox\Sandbox;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\LocalFileStorage;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolProvider;
use Strands\VendedPlugins\Todos;

final class CurrentHarnessAssemblyTest extends TestCase
{
    public function testHarnessAssemblesSelectedToolsAndAnExecutableAgent(): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([
            new FunctionTool('sandbox_shell', 'Run a sandbox command.', [], static fn (): string => ''),
        ]);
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

    public function testZeroSubagentDepthDisablesTheBuiltIn(): void
    {
        $agent = Harness::create(Config::define([
            'builtinTools' => ['*' => false, 'subagent' => ['maxDepth' => 0]],
            'builtinPlugins' => [], 'skills' => false, 'memory' => false, 'session' => false, 'contextManager' => false,
        ]), new ScriptedModel([Events::text('done')]));

        self::assertSame(['manage_background_task'], $agent->toolNames());
        self::assertSame('done', $agent->invoke('continue')->text());
    }

    public function testSupportsThinkingUsesTheHarnessEffortCapabilities(): void
    {
        self::assertTrue(ModelResolver::supportsThinking());
        self::assertTrue(ModelResolver::supportsThinking('bedrock/us.openai.gpt-6-astra'));
        self::assertTrue(ModelResolver::supportsThinking('google/gemini-3.5-flash'));
        self::assertTrue(ModelResolver::supportsThinking(new ScriptedModel([])));
        self::assertFalse(ModelResolver::supportsThinking('bedrock/amazon.nova-micro-v1:0'));
        self::assertFalse(ModelResolver::supportsThinking('ollama/llama3.1'));
    }

    public function testConsumerSuppliedSubagentRunsInTheBackground(): void
    {
        $model = new AgenticScriptedModel([Events::toolUse('subagent', 'child', '{}'), Events::text('parent answer')]);
        $custom = new FunctionTool('subagent', 'Return a delegated result.', [], static fn (): string => 'custom answer');
        $agent = Harness::create(Config::define([
            'builtinTools' => [], 'builtinPlugins' => [], 'skills' => false, 'memory' => false, 'session' => false,
            'contextManager' => false, 'agentConfig' => ['backgroundTasks' => ['never' => ['*', 'subagent']]],
        ]), $model, tools: [$custom]);

        self::assertSame('parent answer', $agent->invoke('delegate')->text());
        self::assertStringContainsString('Background task dispatched', Json::encode($agent->messages()));
        self::assertStringContainsString('custom answer', Json::encode($agent->messages()));
    }

    /** @return iterable<string, array{string, ?bool, bool}> */
    public static function readMediaModes(): iterable
    {
        yield 'model identifier' => ['identifier', null, false];
        yield 'preconfigured model' => ['configured', null, false];
        yield 'one incompatible router candidate' => ['router', null, false];
        yield 'explicit opt-in' => ['identifier', true, true];
        yield 'general model' => ['general', null, true];
    }

    #[DataProvider('readMediaModes')]
    public function testReadDefaultsMediaFromTheModelsItMayCall(string $kind, ?bool $media, bool $returnsImage): void
    {
        $modelId = 'us.openai.gpt-6-astra';
        $bedrock = new BedrockModel($modelId, region: 'us-east-1');
        $general = new ScriptedModel([]);
        $model = match ($kind) {
            'configured' => $bedrock,
            'router' => new ModelRouter([$general, $bedrock]),
            'general' => $general,
            default => null,
        };
        $directory = $this->createMock(Sandbox::class);
        $directory->method('getTools')->willReturn([]);
        $image = "\x89PNG\r\n\x1a\n";
        $path = '/workspace/diagram.png';
        $directory->expects(self::once())->method('readFile')->with($path)->willReturn($image);
        $agent = Harness::create(Config::define([
            'model' => 'bedrock/' . $modelId,
            'builtinTools' => ['*' => false, 'read' => $media === null ? true : ['media' => $media]],
            'builtinPlugins' => [], 'skills' => false, 'memory' => false, 'session' => false, 'contextManager' => false,
        ]), $model, sandbox: $directory);

        $result = $agent->callToolResult('read', ['path' => $path]);
        self::assertSame('success', $result->status);
        if ($returnsImage) {
            self::assertEquals(new ImageBlock('png', ['bytes' => $image]), $result->content[0]);
        } else {
            self::assertInstanceOf(TextBlock::class, $result->content[0]);
            self::assertStringContainsString('cannot view image files', $result->content[0]->text);
        }
    }

    public function testHarnessMemoryUsesTheFetchAnalystAndPersistsAtTheConfiguredDirectory(): void
    {
        $directory = sys_get_temp_dir() . '/strands-harness-memory-' . bin2hex(random_bytes(8));
        $disk = new LocalFileStorage($directory);
        $analyst = new AgenticScriptedModel([Events::text('[{"content":"# Office lamp\nBlue glass is preferred."}]')]);
        $options = Config::define([
            'builtinTools' => ['*' => false, 'web_fetch' => ['model' => ['module' => './analyst.php']]],
            'builtinPlugins' => [], 'session' => false, 'skills' => false, 'contextManager' => false,
            'memory' => ['dir' => $directory],
        ])->toRuntimeOptions(moduleResolver: static fn () => $analyst);

        try {
            $model = new AgenticScriptedModel([Events::text('I will remember that.')]);
            $agent = Harness::create($options, $model);
            $agent->invoke('My office lamp should use blue glass.');
            $agent->shutdown();

            self::assertSame(1, $model->calls);
            self::assertSame(1, $analyst->calls);
            self::assertStringContainsString('My office lamp', $analyst->inputs[0][0]->text() ?? '');
            self::assertSame(['office-lamp.md'], $disk->list());
            self::assertSame("# Office lamp\nBlue glass is preferred.", $disk->read('office-lamp.md'));

            $recallModel = new AgenticScriptedModel([Events::text('Blue glass.')]);
            Harness::create($options, $recallModel)->invoke('What did I say about the office lamp?');
            self::assertStringContainsString('Blue glass is preferred.', Json::encode($recallModel->inputs[0]));
        } finally {
            $disk->delete('office-lamp.md');
            rmdir($directory);
        }
    }

    public function testDelegatesRetainSearchHooksAndReadOnlyRecallWhenToolsAreFiltered(): void
    {
        $directory = sys_get_temp_dir() . '/strands-harness-delegate-' . bin2hex(random_bytes(8));
        $disk = new LocalFileStorage($directory);
        $disk->write('project-lamp.md', '# Project lamp is amber.');
        $invocations = [];
        $hooks = [BeforeInvocationEvent::class => static function (BeforeInvocationEvent $event) use (&$invocations): void {
            $invocations[] = $event->agent;
        }];
        $options = Config::define([
            'builtinTools' => ['*' => false, 'web_search' => 'exa', 'subagent' => true],
            'builtinPlugins' => [], 'session' => false, 'skills' => false, 'contextManager' => false,
            'memory' => ['dir' => $directory],
            'agentConfig' => ['backgroundTasks' => false],
            'agentConfigModules' => ['hooks' => ['module' => './hooks.php']],
        ])->toRuntimeOptions(moduleResolver: static fn () => $hooks);
        $model = new AgenticScriptedModel([
            Events::toolUse('subagent', 'delegate', '{"task":"What color is the project lamp?","tools":[]}'),
            Events::text('The lamp is amber.'),
            Events::text('The delegate confirmed the color.'),
        ]);

        $log = $directory . '.log';
        $originalLog = ini_set('error_log', $log);
        try {
            $agent = Harness::create($options, $model);
            self::assertStringNotContainsString('web_search', Json::encode($agent->toolRegistry()->get('subagent')?->spec()->inputSchema));
            self::assertSame('The delegate confirmed the color.', $agent->invoke('Ask the delegate about the lamp.')->text());
            self::assertCount(2, $invocations);
            self::assertSame($agent, $invocations[0]);
            $child = $invocations[1];
            self::assertNotSame($agent, $child);
            self::assertSame(['web_search', 'search_memory'], $child->toolNames());
            self::assertStringContainsString('# Project lamp is amber.', Json::encode($model->inputs[1]));
            self::assertCount(4, $model->inputs);
            self::assertStringContainsString('Extract facts', $model->inputs[3][0]->text() ?? '');
            $child->shutdown();
            self::assertSame(4, $model->calls);
            self::assertSame(['project-lamp.md'], $disk->list());
        } finally {
            ini_set('error_log', $originalLog === false ? '' : $originalLog);
            if (is_file($log)) {
                unlink($log);
            }
            $disk->delete('project-lamp.md');
            rmdir($directory);
        }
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

    public function testPortableSdkMessagesSchemaPromptAndArchiveReachTheAgent(): void
    {
        $model = new AgenticScriptedModel([Events::text('{"value":7}')]);
        $config = Config::fromJson(<<<'JSON'
        {
            "builtinTools": [], "builtinPlugins": [], "skills": false, "memory": false, "session": false,
            "contextManager": {"strategies": ["large_tool_offloading"], "archive": {"retrieval_tool": false}},
            "agentConfig": {
                "messages": [
                    {"role": "user", "content": [{"text": "First question"}]},
                    {"role": "assistant", "content": [{"text": "First answer"}]}
                ],
                "systemPrompt": [{"text": "Answer directly"}, {"cachePoint": {"type": "default"}}],
                "structuredOutputSchema": {
                    "type": "object", "required": ["value"], "properties": {"value": {"type": "integer"}}
                },
                "concurrentInvocationMode": "unsafe_reentrant"
            }
        }
        JSON);
        $agent = Harness::create($config, $model);
        self::assertSame(ConcurrentInvocationMode::UnsafeReentrant, $agent->concurrentInvocationMode());
        self::assertNotNull($agent->contextManager()?->archive());
        self::assertNotContains('retrieve_context', $agent->toolNames());
        self::assertInstanceOf(CachePointBlock::class, $agent->systemPromptContent()[1] ?? null);
        self::assertSame(['value' => 7], $agent->invoke('Second question')->structuredOutput);
        self::assertSame('First question', $model->inputs[0][0]->text());
        self::assertSame('First answer', $model->inputs[0][1]->text());
    }

    public function testHarnessRejectsAnInvalidPortableContextPipeline(): void
    {
        $config = Config::define([
            'contextManager' => ['strategies' => 'large_tool_offloading'],
            'builtinTools' => [], 'builtinPlugins' => [], 'skills' => false, 'memory' => false, 'session' => false,
        ]);
        $this->expectException(ConfigValidationException::class);
        $this->expectExceptionMessage('list of preset names');
        Harness::create($config, new ScriptedModel([]));
    }

    public function testDelegateCreatesItsOwnManagerWhenTheRootUsesAnInstance(): void
    {
        $rootManager = new ContextManager(strategies: [], archive: false);
        $seen = [];
        $hooks = [BeforeInvocationEvent::class => static function (BeforeInvocationEvent $event) use (&$seen): void {
            $seen[] = $event->agent->contextManager();
        }];
        $options = Config::define([
            'builtinTools' => ['subagent'], 'builtinPlugins' => [], 'skills' => false, 'memory' => false, 'session' => false,
            'agentConfig' => ['backgroundTasks' => false],
            'agentConfigModules' => ['hooks' => ['module' => './hooks.php']],
        ])->toRuntimeOptions(moduleResolver: static fn () => $hooks)->withOverrides(contextManager: $rootManager);
        $model = new AgenticScriptedModel([
            Events::toolUse('subagent', 'child', '{"task":"check"}'),
            Events::text('child answer'),
            Events::text('parent answer'),
        ]);
        $agent = Harness::create($options, $model);
        self::assertSame($rootManager, $agent->contextManager());
        self::assertSame('parent answer', $agent->invoke('Delegate a check.')->text());
        self::assertCount(2, $seen);
        self::assertSame($rootManager, $seen[0]);
        self::assertInstanceOf(ContextManager::class, $seen[1]);
        self::assertNotSame($rootManager, $seen[1]);
        self::assertSame('auto', $seen[1]->preset());

        $disabled = Harness::create($options->withOverrides(contextManager: null), new ScriptedModel([]));
        self::assertNull($disabled->contextManager());
    }

    public function testHarnessReportsToolAndPluginCollisionsBeforeRegisteringEitherTool(): void
    {
        $config = Config::define([
            'builtinTools' => ['web_fetch'], 'builtinPlugins' => ['todos'],
            'skills' => false, 'session' => false, 'memory' => false, 'contextManager' => false,
        ]);
        $model = new ScriptedModel([]);
        $fetch = new FunctionTool('web-fetch', 'Fetch.', [], static fn (): string => '');
        $todo = new FunctionTool('todo-write', 'Record work.', [], static fn (): string => '');
        $consumer = new FunctionTool('custom', 'Run custom work.', [], static fn (): string => '');
        $cases = [
            [[$fetch], '(from a built-in tool and tools)', 'builtinTools'],
            [[$todo], '(from tools and a built-in plugin)', 'builtinPlugins'],
            [[$consumer, $consumer], '(from tools)', 'unique name'],
        ];
        foreach ($cases as [$tools, $sources, $remedy]) {
            try {
                Harness::create($config, $model, tools: $tools);
                self::fail('The colliding tool was accepted.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString($sources, $error->getMessage());
                self::assertStringContainsString($remedy, $error->getMessage());
            }
        }

        $agent = Harness::create($config, $model, tools: [[$consumer]], plugins: [new Todos(pluginName: 'customTodos')]);
        self::assertSame(['web_fetch', 'custom', 'todo_write', 'manage_background_task'], $agent->toolNames());
        self::assertSame('', $agent->callTool('custom', []));
    }

    public function testHarnessPreflightIncludesMemoryStoreTools(): void
    {
        $store = new class implements MemoryStore, ToolProvider {
            public function config(): MemoryStoreConfig
            {
                return new MemoryStoreConfig('knowledge');
            }

            public function search(string $query, ?SearchOptions $options = null): array
            {
                return [];
            }

            /** @return list<FunctionTool> */
            public function tools(): array
            {
                return [new FunctionTool('knowledge_query', 'Search the knowledge base.', [], static fn (): string => 'found')];
            }
        };
        $memory = new MemoryManager([$store]);
        $options = Config::define([
            'builtinTools' => [], 'builtinPlugins' => [],
            'skills' => false, 'session' => false, 'contextManager' => false,
        ])->toOptions()->withOverrides(memoryManager: $memory);
        self::assertSame(['search_memory', 'knowledge_query'], array_map(static fn (Tool $tool): string => $tool->name(), $memory->tools()));
        $agent = Harness::create($options, new ScriptedModel([]));
        self::assertSame('found', $agent->callTool('knowledge_query', []));

        $collision = new FunctionTool('knowledge-query', 'Search.', [], static fn (): string => 'conflict');
        $this->expectExceptionMessage("Tool name 'knowledge_query' is registered more than once (from tools and memory).");
        Harness::create($options, new ScriptedModel([]), tools: [$collision]);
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
