<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Tools\FunctionTool;
use Strands\Tools\StaticToolProvider;
use Strands\Tools\ToolChoice;
use Strands\Tools\ToolRegistry;
use Strands\Tools\ToolStreamEvent;

final class ToolingCoverageTest extends TestCase
{
    public function testToolChoiceAndToolStreamEventSerialize(): void
    {
        $auto = ToolChoice::auto();
        self::assertArrayHasKey("auto", $auto->toArray());
        self::assertInstanceOf(\stdClass::class, $auto->toArray()["auto"]);
        self::assertEquals($auto->toArray(), $auto->jsonSerialize());

        $any = ToolChoice::any();
        self::assertArrayHasKey("any", $any->toArray());
        self::assertInstanceOf(\stdClass::class, $any->toArray()["any"]);

        $tool = ToolChoice::tool("lookup_tool");
        self::assertSame(
            ["tool" => ["name" => "lookup_tool"]],
            $tool->toArray(),
        );
        self::assertSame($tool->toArray(), $tool->jsonSerialize());

        $event = new ToolStreamEvent(["step" => 1]);
        self::assertSame(
            ["type" => "toolStreamEvent", "data" => ["step" => 1]],
            $event->toArray(),
        );
        self::assertSame($event->toArray(), $event->jsonSerialize());
    }

    public function testToolChoiceRejectsInvalidToolNames(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ToolChoice::tool("bad name");
    }

    public function testStaticToolProviderSupportsIterablesAndConsumerKeyTypes(): void
    {
        $provider = new StaticToolProvider($this->toolGenerator());
        self::assertCount(2, $provider->tools());
        self::assertCount(2, $provider->loadTools());
        self::assertFalse($provider->hasConsumers());

        $objectConsumer = new \stdClass();
        $resourceConsumer = fopen("php://memory", "r");
        self::assertIsResource($resourceConsumer);

        try {
            $provider->addConsumer("scalar");
            $provider->addConsumer(null);
            $provider->addConsumer(["id" => 1]);
            $provider->addConsumer($objectConsumer);
            $provider->addConsumer($resourceConsumer);

            self::assertTrue($provider->hasConsumers());
            self::assertCount(5, $provider->consumers());

            $provider->removeConsumer("scalar");
            $provider->removeConsumer(null);
            $provider->removeConsumer(["id" => 1]);
            $provider->removeConsumer($objectConsumer);
            $provider->removeConsumer($resourceConsumer);

            self::assertFalse($provider->hasConsumers());
            self::assertSame([], $provider->consumers());
        } finally {
            fclose($resourceConsumer);
        }

        $registry = $provider->registry();
        self::assertInstanceOf(ToolRegistry::class, $registry);
        self::assertNotNull($registry->get("alpha_tool"));
        self::assertNotNull($registry->get("beta_tool"));
    }

    public function testToolRegistryDiscoversInitializesAndManagesDynamicTools(): void
    {
        $directory = $this->temporaryDirectory();
        $toolsDirectory = $directory . DIRECTORY_SEPARATOR . "tools";
        mkdir($toolsDirectory);
        $toolFile =
            $toolsDirectory . DIRECTORY_SEPARATOR . "discovered_tool.php";
        file_put_contents(
            $toolFile,
            <<<'PHP'
            <?php

            declare(strict_types=1);

            use Strands\Tools\FunctionTool;

            return new FunctionTool(
                "discovered_tool",
                "Discovered from disk.",
                ["type" => "object"],
                static fn(): string => "disk",
            );
            PHP
            ,
        );
        file_put_contents(
            $toolsDirectory . DIRECTORY_SEPARATOR . "__ignore.php",
            "<?php return [];\n",
        );

        $registry = new ToolRegistry();

        try {
            self::assertSame([], $registry->initializeTools());
            self::assertSame(
                [realpath($toolsDirectory)],
                $registry->getToolDirectories($directory),
            );
            self::assertSame(
                ["discovered_tool" => realpath($toolFile)],
                $registry->discoverToolFiles([$toolsDirectory]),
            );
            self::assertSame(
                ["discovered_tool"],
                $registry->initializeTools(true, [$toolsDirectory]),
            );
            self::assertArrayHasKey(
                "discovered_tool",
                $registry->dynamicTools(),
            );
            self::assertSame(
                ["discovered_tool"],
                array_keys($registry->getAllToolsConfig()),
            );
            self::assertSame(
                "discovered_tool",
                $registry->getAllToolSpecs()[0]->name,
            );

            $beta = new FunctionTool(
                "beta_tool",
                "Beta tool.",
                ["type" => "object"],
                static fn(): string => "beta",
            );
            $registry->registerDynamicTool($beta, $toolFile);
            self::assertSame($beta, $registry->get("beta_tool"));

            $replacement = new FunctionTool(
                "beta_tool",
                "Replacement beta tool.",
                ["type" => "object"],
                static fn(): string => "replacement",
            );
            $registry->replace($replacement);
            self::assertSame($replacement, $registry->get("beta_tool"));

            $registry->remove("beta_tool");
            self::assertNull($registry->get("beta_tool"));
            self::assertFalse(isset($registry->dynamicTools()["beta_tool"]));
        } finally {
            @unlink($toolFile);
            @unlink($toolsDirectory . DIRECTORY_SEPARATOR . "__ignore.php");
            @rmdir($toolsDirectory);
            @rmdir($directory);
        }
    }

    public function testToolRegistryHandlesProvidersAndCleanupErrors(): void
    {
        $tool = new FunctionTool(
            "provided_tool",
            "Provided tool.",
            ["type" => "object"],
            static fn(): string => "provided",
        );
        $provider = new class ($tool) {
            public array $addedConsumers = [];
            public array $removedConsumers = [];

            public function __construct(private FunctionTool $tool)
            {
            }

            public function tools(): array
            {
                return [$this->tool];
            }

            public function addConsumer(mixed $consumerId): void
            {
                $this->addedConsumers[] = $consumerId;
            }

            public function removeConsumer(mixed $consumerId): void
            {
                $this->removedConsumers[] = $consumerId;
            }
        };

        $registry = new ToolRegistry();
        $registry->addProvider($provider);
        $registryId = $registry->registryId();

        self::assertSame([$registryId], $provider->addedConsumers);
        self::assertSame([$provider], $registry->providers());
        self::assertNotNull($registry->get("provided_tool"));

        $registry->removeProvider($provider, false);
        self::assertSame([$registryId], $provider->removedConsumers);
        self::assertSame([], $registry->providers());
        self::assertNotNull($registry->get("provided_tool"));

        $cleanupProvider = new class {
            public function tools(): array
            {
                return [];
            }

            public function removeConsumer(mixed $consumerId): void
            {
                throw new \RuntimeException("cleanup failed");
            }
        };

        $registry->addProvider($cleanupProvider);

        try {
            $registry->cleanup();
            self::fail("Expected cleanup failure to be rethrown.");
        } catch (\RuntimeException $exception) {
            self::assertSame("cleanup failed", $exception->getMessage());
        }

        self::assertSame([], $registry->providers());
    }

    public function testToolRegistryRejectsInvalidProviderAndInvalidReplacementTargets(): void
    {
        $registry = new ToolRegistry();

        try {
            $registry->addProvider(
                new class {
                    public function tools(): int
                    {
                        return 1;
                    }
                },
            );
            self::fail("Expected invalid provider return value to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Tool providers must return an iterable from tools().",
                $exception->getMessage(),
            );
        }

        try {
            $registry->registerDynamicTool(
                new FunctionTool(
                    "duplicate_tool",
                    "Original tool.",
                    ["type" => "object"],
                    static fn(): string => "one",
                ),
            );
            $registry->registerDynamicTool(
                new FunctionTool(
                    "duplicate_tool",
                    "Duplicate tool.",
                    ["type" => "object"],
                    static fn(): string => "two",
                ),
            );
            self::fail(
                "Expected duplicate dynamic tool registration to throw.",
            );
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Tool 'duplicate_tool' already exists.",
                $exception->getMessage(),
            );
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "Cannot replace tool 'missing_tool' - tool does not exist.",
        );
        $registry->replace(
            new FunctionTool(
                "missing_tool",
                "Missing tool.",
                ["type" => "object"],
                static fn(): string => "missing",
            ),
        );
    }

    /** @return \Generator<int, FunctionTool> */
    private function toolGenerator(): \Generator
    {
        yield new FunctionTool(
            "alpha_tool",
            "Alpha tool.",
            ["type" => "object"],
            static fn(): string => "alpha",
        );
        yield new FunctionTool(
            "beta_tool",
            "Beta tool.",
            ["type" => "object"],
            static fn(): string => "beta",
        );
    }

    private function temporaryDirectory(): string
    {
        $directory =
            sys_get_temp_dir() .
            DIRECTORY_SEPARATOR .
            uniqid("strands-tooling-", true);
        if (!mkdir($directory) && !is_dir($directory)) {
            throw new \RuntimeException(
                sprintf("Unable to create temporary directory: %s", $directory),
            );
        }

        return $directory;
    }
}
