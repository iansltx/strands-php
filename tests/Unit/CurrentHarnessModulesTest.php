<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Harness\Config;
use Strands\Harness\Harness;
use Strands\Messages\Message;
use Strands\Sandbox\NotASandboxLocalEnvironment;
use Strands\Support\Json;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class CurrentHarnessModulesTest extends TestCase
{
    public function testTrustedPhpModulesAssembleAWorkingHarness(): void
    {
        $directory = sys_get_temp_dir() . '/strands-harness-modules-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $file = $directory . '/configured.php';
        file_put_contents($file, <<<'PHP'
        <?php
        declare(strict_types=1);

        use Strands\Agent\Agent;
        use Strands\Agent\AgentConfig;
        use Strands\Hooks\BeforeInvocationEvent;
        use Strands\Sandbox\NotASandboxLocalEnvironment;
        use Strands\Storage\InMemoryStorage;
        use Strands\Tests\Fixtures\Events;
        use Strands\Tests\Fixtures\ScriptedModel;
        use Strands\Tools\FunctionTool;
        use Strands\VendedMemoryStores\TestMemoryStore;
        use Strands\VendedPlugins\Todos;

        $model = new ScriptedModel([Events::text('{"value":7}')]);
        $store = new TestMemoryStore('fixture', ephemeral: true);
        $store->add('known preference for modules');
        return [
            'default' => $model,
            'primary' => $model,
            'tool' => FunctionTool::fromCallable(static fn (string $name): string => 'Hello ' . $name, 'module_tool'),
            'agent' => static fn () => Amp\async(static fn (): Agent => new Agent(new AgentConfig(
                new ScriptedModel([Events::text('Module specialist answer')]), name: 'module_specialist',
            ))),
            'plugin' => new Todos(),
            'sandbox' => new NotASandboxLocalEnvironment(),
            'storage' => new InMemoryStorage(),
            'stores' => [$store],
            'hooks' => [BeforeInvocationEvent::class => static function (BeforeInvocationEvent $event): void {
                $event->agent->appState->set('module_hook_ran', true);
            }],
            'schema' => ['type' => 'object', 'required' => ['value'], 'properties' => ['value' => ['type' => 'integer']]],
        ];
        PHP);
        try {
            $path = ['module' => './configured.php'];
            $config = Config::define([
                'name' => 'Module host',
                'builtinTools' => [], 'builtinPlugins' => [], 'session' => false,
                'skills' => false, 'contextManager' => false, 'memory' => true,
                'modelModule' => $path,
                'tools' => [$path + ['export' => 'tool']],
                'subagents' => [$path + ['export' => 'agent']],
                'plugins' => [$path + ['export' => 'plugin']],
                'sandbox' => $path + ['export' => 'sandbox'],
                'memoryStores' => [$path + ['export' => 'stores']],
                'agentConfigModules' => [
                    'auxModel' => $path + ['export' => 'primary'],
                    'storage' => $path + ['export' => 'storage'],
                    'hooks' => $path + ['export' => 'hooks'],
                    'structuredOutputSchema' => $path + ['export' => 'schema'],
                ],
            ]);
            $options = $config->toRuntimeOptions($directory);
            $agent = Harness::create($options);

            self::assertSame('Module host', $agent->name());
            self::assertSame($options->toArray()['model'], $agent->auxModel());
            self::assertSame($options->toArray()['storage'], $agent->storage());
            self::assertInstanceOf(NotASandboxLocalEnvironment::class, $agent->sandbox());
            self::assertContains('todo_write', $agent->toolNames());
            self::assertContains('search_memory', $agent->toolNames());
            self::assertSame('Hello PHP', $agent->callTool('module_tool', ['name' => 'PHP']));
            $specialist = $agent->callToolResult('module_specialist', ['input' => 'work']);
            self::assertSame('success', $specialist->status);
            self::assertStringContainsString('Module specialist answer', Json::encode($specialist));
            self::assertStringContainsString('known preference for modules', Json::encode($agent->callTool('search_memory', ['query' => 'modules'])));
            self::assertSame(['value' => 7], $agent->invoke(Message::user('give me a value')->content)->structuredOutput);
            self::assertTrue($agent->appState->get('module_hook_ran'));
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    public function testResolverCanSupplyPortableReferencesAndSkipsDisabledStores(): void
    {
        $main = new ScriptedModel([Events::text('first')]);
        $analyst = new ScriptedModel([Events::text('analysis')]);
        $references = [];
        $config = Config::define([
            'builtinTools' => ['*' => false, 'web_fetch' => ['model' => ['module' => 'small', 'language' => 'python']]],
            'modelModule' => ['module' => 'main', 'language' => 'typescript'],
            'memory' => false,
            'memoryStores' => [['module' => 'skipped', 'language' => 'python']],
        ]);
        $options = $config->toRuntimeOptions(moduleResolver: static function (\stdClass $reference, string $base) use ($main, $analyst, &$references): ScriptedModel {
            self::assertDirectoryExists($base);
            $references[] = [$reference->module, $reference->language];

            return match ($reference->module) {
                'main' => $main,
                'small' => $analyst,
                default => throw new \LogicException('A disabled memory store should be skipped.'),
            };
        })->toArray();

        self::assertSame($main, $options['model']);
        self::assertSame($analyst, $options['builtinTools']->web_fetch->model);
        self::assertSame([['main', 'typescript'], ['small', 'python']], $references);
    }
}
