<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\AgentBase;
use Strands\Agent\AgentResult;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Agent\StateStore;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolRegistry;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class ToolRegistryCoverageTest extends TestCase
{
    public function testRegistryReloadsStoredToolsAndCanDiscoverToolsFromCurrentWorkingDirectory(): void
    {
        $directory = $this->temporaryDirectory();
        $storedFile = $directory . DIRECTORY_SEPARATOR . "versioned_tool.php";
        file_put_contents($storedFile, $this->toolFile("versioned_tool", "v1"));

        $registry = new ToolRegistry();

        try {
            $registry->loadToolFromFilepath("versioned_tool", $storedFile);
            self::assertSame(
                "v1",
                $this->runTool($registry->get("versioned_tool"), []),
            );

            file_put_contents(
                $storedFile,
                $this->toolFile("versioned_tool", "v2"),
            );
            $registry->reloadTool("versioned_tool");
            self::assertSame(
                "v2",
                $this->runTool($registry->get("versioned_tool"), []),
            );

            $cwd = getcwd();
            $discoveryRoot = $directory . DIRECTORY_SEPARATOR . "discovery";
            $toolsDirectory = $discoveryRoot . DIRECTORY_SEPARATOR . "tools";
            mkdir($discoveryRoot);
            mkdir($toolsDirectory);
            file_put_contents(
                $toolsDirectory . DIRECTORY_SEPARATOR . "discovered_reload.php",
                $this->toolFile("discovered_reload", "disk"),
            );

            try {
                chdir($discoveryRoot);
                $discoveryRegistry = new ToolRegistry();
                self::assertSame(
                    [realpath($toolsDirectory)],
                    $discoveryRegistry->getToolsDirs(),
                );
                $discoveryRegistry->reloadTool("discovered_reload");
                self::assertSame(
                    "disk",
                    $this->runTool(
                        $discoveryRegistry->get("discovered_reload"),
                        [],
                    ),
                );
            } finally {
                if ($cwd !== false) {
                    chdir($cwd);
                }
            }

            try {
                $registry->reloadTool("missing_tool");
                self::fail("Expected missing tool reload to throw.");
            } catch (\RuntimeException $exception) {
                self::assertSame(
                    "No tool file found for: missing_tool",
                    $exception->getMessage(),
                );
            }
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testRegistryNormalizesAgentBackedToolsAndRejectsInvalidInputs(): void
    {
        $agent = new class implements AgentBase {
            public mixed $capturedInput = null;

            public function id(): string
            {
                return "agent-id";
            }

            public function name(): string
            {
                return "Child Agent!";
            }

            public function description(): ?string
            {
                return null;
            }

            public function invoke(
                string|\Strands\Messages\ContentBlock|array $input,
                ?InvokeOptions $options = null,
            ): AgentResult {
                $this->capturedInput = $input;

                return new AgentResult(
                    lastMessage: Message::assistant("child result"),
                    stopReason: StopReason::EndTurn,
                    messages: [Message::assistant("child result")],
                    invocationState: ["trace" => "child"],
                );
            }
        };
        $registry = new ToolRegistry();
        $registry->add($agent);

        $tool = $registry->get("child_agent");
        self::assertInstanceOf(Tool::class, $tool);
        self::assertSame(
            "Invoke the child Strands agent.",
            $tool->description(),
        );
        self::assertSame(["input"], $tool->spec()->inputSchema["required"]);

        $state = new StateStore(["trace" => "seed"]);
        $result = $this->runToolResult($tool, ["input" => "delegate"], $state);

        self::assertSame("delegate", $agent->capturedInput);
        self::assertSame("child", $state->get("trace"));
        self::assertSame("child result", $result->content[0]->text);

        $registry->add("trim");
        self::assertNotNull($registry->get("trim"));
        self::assertSame(
            "hello",
            $this->runTool($registry->get("trim"), ["string" => "  hello  "]),
        );

        try {
            $registry->add(new \stdClass());
            self::fail("Expected invalid registry entry to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString(
                "ToolRegistry entries must be Tool instances",
                $exception->getMessage(),
            );
        }

        try {
            $registry->addProvider(
                new class {
                    public function loadTools(): int
                    {
                        return 1;
                    }
                },
            );
            self::fail("Expected invalid loadTools() return value to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                "Tool providers must return an iterable from loadTools().",
                $exception->getMessage(),
            );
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
            uniqid("strands-tool-registry-", true);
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

    /** @param array<string, mixed> $input */
    private function runTool(Tool $tool, array $input): string
    {
        $result = $this->runToolResult($tool, $input);

        return $result->content[0]->text;
    }

    /** @param array<string, mixed> $input */
    private function runToolResult(
        Tool $tool,
        array $input,
        ?StateStore $state = null,
    ): \Strands\Messages\ToolResultBlock {
        $generator = $tool->stream(
            new ToolContext(
                new ToolUseBlock($tool->name(), "tool-1", $input),
                new Agent(
                    new AgentConfig(new ScriptedModel([Events::text("ok")])),
                ),
                $state ?? new StateStore(),
            ),
        );
        iterator_to_array($generator, false);

        return $generator->getReturn();
    }
}
