<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Countable;
use IteratorAggregate;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\StateStore;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolRegistry;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolProvider;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class FunctionToolRegistryExtraCoverageTest extends TestCase
{
    public function testFunctionToolCoversMoreCallableInferenceAndRuntimeBranches(): void
    {
        $closureTool = FunctionTool::fromCallable(static function (): string {
            return "closure";
        }, "closure_tool");
        self::assertSame("closure_tool", $closureTool->name());
        self::assertSame("Invoke closure_tool.", $closureTool->description());
        self::assertSame(
            "closure",
            $this->runTool($closureTool, "scalar-input"),
        );

        $className = "NamedFunctionToolInvoker" . bin2hex(random_bytes(4));
        eval(
            "final class " .
                $className .
                " { public function __invoke(): string { return 'invokable'; } }"
        );
        $invokable = new $className();
        $invokableTool = FunctionTool::fromCallable($invokable);
        self::assertSame(strtolower($className), $invokableTool->name());
        self::assertSame(
            "Invoke " . strtolower($className) . ".",
            $invokableTool->description(),
        );
        self::assertSame("invokable", $this->runTool($invokableTool, []));

        $annotationOnly = new class {
            /** @return string
             * @param list<mixed> $items
             */
            public function annotationOnly(
                bool $flag,
                array $items,
                object $payload,
                Countable&IteratorAggregate $collection,
                mixed $anything,
            ): string {
                return $flag ? "yes" : "no";
            }
        };
        $methodTool = FunctionTool::fromCallable([
            $annotationOnly,
            "annotationOnly",
        ]);
        $spec = $methodTool->spec();
        self::assertSame("annotationonly", $methodTool->name());
        self::assertSame("Invoke annotationonly.", $methodTool->description());
        self::assertSame(
            ["type" => "boolean"],
            $spec->inputSchema["properties"]["flag"],
        );
        self::assertSame(
            ["type" => "array"],
            $spec->inputSchema["properties"]["items"],
        );
        self::assertSame(
            ["type" => "object"],
            $spec->inputSchema["properties"]["payload"],
        );
        self::assertInstanceOf(
            \stdClass::class,
            $spec->inputSchema["properties"]["collection"],
        );
        self::assertInstanceOf(
            \stdClass::class,
            $spec->inputSchema["properties"]["anything"],
        );

        $missingTool = FunctionTool::fromCallable(static function (
            string $required,
        ): string {
            return $required;
        }, "missing_tool");
        $result = $this->runToolResult($missingTool, []);
        self::assertSame("error", $result->status);
        self::assertStringContainsString(
            'Missing required property "required".',
            $result->content[0]->text,
        );
    }

    public function testToolRegistryCoversStringProvidersAndAgentNormalizationPaths(): void
    {
        $directory = $this->temporaryDirectory();
        $toolFile = $directory . DIRECTORY_SEPARATOR . "string_tool.php";
        file_put_contents(
            $toolFile,
            $this->toolFile("string_tool", "from-file"),
        );
        $selectorFile = $directory . DIRECTORY_SEPARATOR . "selector_tool.php";
        file_put_contents(
            $selectorFile,
            $this->toolFile("selected_tool", "selected"),
        );

        $registry = new ToolRegistry();
        $provider = new class implements ToolProvider {
            public function tools(): iterable
            {
                return [
                    new FunctionTool(
                        "provider_tool",
                        "Provided.",
                        ["type" => "object"],
                        static fn(): string => "provided",
                    ),
                ];
            }
        };
        $loaderProvider = new class {
            /** @var list<mixed> */
            public array $added = [];
            /** @var list<mixed> */
            public array $removed = [];

            /** @return list<Tool> */
            public function loadTools(): iterable
            {
                return [
                    new FunctionTool(
                        "loader_tool",
                        "Loaded.",
                        ["type" => "object"],
                        static fn(): string => "loaded",
                    ),
                ];
            }

            public function addConsumer(mixed $id): void
            {
                $this->added[] = $id;
            }

            public function removeConsumer(mixed $id): void
            {
                $this->removed[] = $id;
            }
        };

        try {
            $registry->add($toolFile);
            $registry->add($selectorFile . ":selected_tool");
            $registry->add([$provider, ["trim"]]);
            $registry->addProvider($loaderProvider);

            $agent = new Agent(
                new AgentConfig(
                    model: new ScriptedModel([Events::text("agent result")]),
                    name: "",
                    id: "agent-id",
                ),
            );
            $registry->add($agent);

            self::assertSame(
                "from-file",
                $this->runRegistryTool($registry, "string_tool", []),
            );
            self::assertSame(
                "selected",
                $this->runRegistryTool($registry, "selected_tool", []),
            );
            self::assertSame(
                "provided",
                $this->runRegistryTool($registry, "provider_tool", []),
            );
            self::assertSame(
                "loaded",
                $this->runRegistryTool($registry, "loader_tool", []),
            );
            self::assertSame(
                "hello",
                $this->runRegistryTool($registry, "trim", [
                    "string" => "  hello  ",
                ]),
            );
            self::assertSame(
                "agent result",
                $this->runRegistryTool($registry, "agent", [
                    "input" => "delegate",
                ]),
            );

            self::assertSame([], $registry->discoverToolModules());
            self::assertSame(
                "lookup",
                $registry->validateToolSpec(
                    new ToolSpec("lookup", "Looks up."),
                )["name"],
            );
            self::assertArrayHasKey(
                "string_tool",
                $registry->getAllToolsConfig(),
            );
            self::assertArrayHasKey("selected_tool", $registry->dynamicTools());
            self::assertSame([$registry->registryId()], $loaderProvider->added);

            $registry->removeProvider($loaderProvider);
            self::assertNull($registry->get("loader_tool"));
            self::assertSame(
                [$registry->registryId()],
                $loaderProvider->removed,
            );

            try {
                $registry->addProvider(
                    new class {
                    },
                );
                self::fail("Expected invalid provider object to throw.");
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString(
                    "Tool providers must implement ToolProvider",
                    $exception->getMessage(),
                );
            }
        } finally {
            $this->removeDirectory($directory);
        }
    }

    private function toolFile(string $name, string $value): string
    {
        return <<<PHP
        <?php

        declare(strict_types=1);

        use Strands\Tools\FunctionTool;

        return new FunctionTool(
            "$name",
            "Generated tool.",
            ["type" => "object"],
            static fn(): string => "$value",
        );
        PHP;
    }

    private function temporaryDirectory(): string
    {
        $directory =
            sys_get_temp_dir() .
            DIRECTORY_SEPARATOR .
            uniqid("strands-ftre-", true);
        if (!mkdir($directory) && !is_dir($directory)) {
            throw new \RuntimeException(
                sprintf("Unable to create temporary directory: %s", $directory),
            );
        }

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === "." || $entry === "..") {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }

            @unlink($path);
        }

        @rmdir($directory);
    }

    /** @param array<string, mixed>|string $input */
    private function runTool(Tool $tool, array|string $input): string
    {
        return $this->runToolResult($tool, $input)->content[0]->text;
    }

    /** @param array<string, mixed>|string $input */
    private function runToolResult(
        Tool $tool,
        array|string $input,
    ): \Strands\Messages\ToolResultBlock {
        $generator = $tool->stream(
            new ToolContext(
                new ToolUseBlock($tool->name(), "tool-1", $input),
                new Agent(
                    new AgentConfig(new ScriptedModel([Events::text("ok")])),
                ),
                new StateStore(),
            ),
        );
        iterator_to_array($generator, false);

        return $generator->getReturn();
    }

    /** @param array<string, mixed> $input */
    private function runRegistryTool(
        ToolRegistry $registry,
        string $name,
        array $input,
    ): string {
        $tool = $registry->get($name);
        self::assertInstanceOf(Tool::class, $tool);

        return $this->runTool($tool, $input);
    }
}
