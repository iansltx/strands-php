<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Models\Model;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;
use Strands\Sandbox\NotASandboxLocalEnvironment;
use Strands\Sandbox\Sandbox;
use Strands\Storage\InMemoryStorage;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\NamespacedStorage;
use Strands\Storage\Storage;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;

final class CurrentAgentSandboxTest extends TestCase
{
    public function testHostDefaultIsStableWithinAnAgentButNotSharedAcrossAgents(): void
    {
        $first = new Agent(new AgentConfig(new ScriptedModel([])));
        $second = new Agent(new AgentConfig(new ScriptedModel([]), sandbox: null));

        self::assertInstanceOf(NotASandboxLocalEnvironment::class, $first->sandbox());
        self::assertInstanceOf(NotASandboxLocalEnvironment::class, $second->sandbox());
        self::assertSame($first->sandbox(), $first->sandbox());
        self::assertNotSame($first->sandbox(), $second->sandbox());
        self::assertSame([], $first->toolRegistry()->specs(), 'The host default vends no tools.');
    }

    public function testSuppliedSandboxIsPreservedExactly(): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects(self::once())->method('getTools')->willReturn([]);
        $config = new AgentConfig(new ScriptedModel([]), sandbox: $sandbox);
        $agent = new Agent($config);

        self::assertSame($sandbox, $config->sandbox);
        self::assertSame($sandbox, $agent->sandbox());
        self::assertSame($agent->sandbox(), $agent->sandbox());
    }

    #[DataProvider('invalidSandboxes')]
    public function testSandboxConfigurationRequiresTheRealSandboxContract(mixed $invalid): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('sandbox');
        new Agent(new AgentConfig(new ScriptedModel([]), sandbox: $invalid));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidSandboxes(): iterable
    {
        yield 'string' => ['not-a-sandbox'];
        yield 'boolean opt-out is not the PHP contract' => [false];
        yield 'unrelated object' => [new \stdClass()];
    }

    public function testSandboxVendedToolsAreRegisteredWithoutReplacingUserTools(): void
    {
        $user = FunctionTool::fromCallable(static fn (): string => 'user implementation', 'sandbox_shell');
        $shadowed = FunctionTool::fromCallable(static fn (): string => 'sandbox implementation', 'sandbox_shell');
        $editor = FunctionTool::fromCallable(static fn (): string => 'editor implementation', 'sandbox_file_editor');
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects(self::once())->method('getTools')->willReturn([$shadowed, $editor]);
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), tools: [$user], sandbox: $sandbox));

        self::assertSame($user, $agent->toolRegistry()->get('sandbox_shell'));
        self::assertSame($editor, $agent->toolRegistry()->get('sandbox_file_editor'));
        self::assertSame('user implementation', $agent->callTool('sandbox_shell'));
        self::assertSame('editor implementation', $agent->callTool('sandbox_file_editor'));
    }

    #[DataProvider('fileStorageCases')]
    public function testExplicitSandboxRebindsFileStorageWithoutMutatingTheSuppliedStorage(bool $namespaced): void
    {
        $previous = $this->createMock(Sandbox::class);
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $storage = self::fileStorage($previous, $namespaced);
        $path = '/virtual/root/' . ($namespaced ? 'tenant/research/' : '') . 'entry';
        $previous->expects(self::never())->method('writeFile');
        $previous->expects(self::once())->method('readFile')->with($path)->willReturn('original binding');
        $sandbox->expects(self::once())->method('writeFile')->with($path, 'new binding');
        $sandbox->expects(self::once())->method('readFile')->with($path)->willReturn('new binding');
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), storage: $storage, sandbox: $sandbox));
        $bound = $agent->storage();

        self::assertNotSame($storage, $bound);
        self::assertInstanceOf($namespaced ? NamespacedStorage::class : LocalFileStorage::class, $bound);
        $bound->write('entry', 'new binding');
        self::assertSame('new binding', $bound->read('entry'));
        self::assertSame('original binding', $storage->read('entry'));
    }

    #[DataProvider('fileStorageCases')]
    public function testOmittingSandboxDoesNotRebindOrDowngradeTheSuppliedStorage(bool $namespaced): void
    {
        $storage = self::fileStorage($this->createStub(Sandbox::class), $namespaced);
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), storage: $storage));

        self::assertInstanceOf(NotASandboxLocalEnvironment::class, $agent->sandbox());
        self::assertSame($storage, $agent->storage());
    }

    #[DataProvider('fileStorageCases')]
    public function testAlreadyBoundFileStorageKeepsItsIdentity(bool $namespaced): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects(self::once())->method('getTools')->willReturn([]);
        $storage = self::fileStorage($sandbox, $namespaced);
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), storage: $storage, sandbox: $sandbox));

        self::assertSame($storage, $agent->storage());
    }

    /** @return iterable<string, array{bool}> */
    public static function fileStorageCases(): iterable
    {
        yield 'plain file storage' => [false];
        yield 'nested file storage namespace' => [true];
    }

    public function testSandboxDoesNotReplaceDefaultOrExplicitInMemoryStorage(): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $sandbox->expects(self::never())->method('readFile');
        $sandbox->expects(self::never())->method('writeFile');
        $default = new Agent(new AgentConfig(new ScriptedModel([]), sandbox: $sandbox));
        self::assertInstanceOf(InMemoryStorage::class, $default->storage());
        $default->storage()->write('entry', 'default memory');
        self::assertSame('default memory', $default->storage()->read('entry'));

        $root = new InMemoryStorage();
        foreach ([$root, $root->namespace('tenant')] as $storage) {
            $agent = new Agent(new AgentConfig(new ScriptedModel([]), storage: $storage, sandbox: $sandbox));
            self::assertSame($storage, $agent->storage());
            $agent->storage()->write('entry', 'explicit memory');
            self::assertSame('explicit memory', $storage->read('entry'));
        }
        self::assertSame(['entry', 'tenant/entry'], $root->list());
    }

    public function testSandboxToolsAndBoundStorageAreReadyBeforePluginsInitialize(): void
    {
        $previous = $this->createMock(Sandbox::class);
        $previous->expects(self::never())->method('writeFile');
        $sandbox = $this->createMock(Sandbox::class);
        $tool = FunctionTool::fromCallable(static fn (): string => 'probe', 'sandbox_probe');
        $sandbox->method('getTools')->willReturn([$tool]);
        $sandbox->expects(self::once())->method('writeFile')->with('/virtual/root/plugin/data', 'plugin value');
        $plugin = new class implements Plugin, RuntimePlugin {
            public ?Sandbox $observedSandbox = null;
            public ?Storage $observedStorage = null;
            public bool $sandboxToolRegistered = false;

            public function name(): string
            {
                return 'test:sandbox-initialization';
            }

            public function decorateModel(Model $model): Model
            {
                return $model;
            }

            public function initialize(Agent $agent): void
            {
                $this->observedSandbox = $agent->sandbox();
                $this->observedStorage = $agent->storage();
                $this->sandboxToolRegistered = $agent->toolRegistry()->get('sandbox_probe') !== null;
                $agent->storage()->write('plugin/data', 'plugin value');
            }
        };
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([]),
            storage: self::fileStorage($previous, false),
            sandbox: $sandbox,
            plugins: [$plugin],
        ));

        self::assertSame($sandbox, $plugin->observedSandbox);
        self::assertSame($agent->storage(), $plugin->observedStorage);
        self::assertTrue($plugin->sandboxToolRegistered);
    }

    private static function fileStorage(Sandbox $sandbox, bool $namespaced): Storage
    {
        $storage = new LocalFileStorage('/virtual/root', sandbox: $sandbox);

        return $namespaced ? $storage->namespace('tenant')->namespace('research') : $storage;
    }
}
