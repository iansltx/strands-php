<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolRegistry;
use Strands\Tools\ToolWatcher;
use Strands\Agent\StateStore;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class ToolWatcherCoverageTest extends TestCase
{
    public function testWatcherExposesStateStartsReloadsAndRemovesFiles(): void
    {
        $directory = $this->temporaryDirectory();
        $toolsDirectory = $directory . DIRECTORY_SEPARATOR . "tools";
        $missingDirectory = $directory . DIRECTORY_SEPARATOR . "missing";
        mkdir($toolsDirectory);
        $toolPath = $toolsDirectory . DIRECTORY_SEPARATOR . "watched_tool.php";
        $ignoredPath = $toolsDirectory . DIRECTORY_SEPARATOR . "__ignored.php";
        file_put_contents($toolPath, $this->toolFile("watched_tool", "v1"));
        file_put_contents($ignoredPath, "<?php return [];\n");

        $registry = new ToolRegistry();
        $watcher = new ToolWatcher(
            $registry,
            directories: [$missingDirectory, $toolsDirectory],
            extensions: [".php"],
            pollIntervalMilliseconds: 0,
        );

        try {
            self::assertSame([$missingDirectory, $toolsDirectory], $watcher->directories());
            self::assertArrayHasKey(realpath($toolPath), $watcher->snapshot());
            self::assertArrayNotHasKey(realpath($ignoredPath), $watcher->snapshot());

            $watcher->start(1);

            file_put_contents($toolPath, $this->toolFile("watched_tool", "v2"));
            self::assertSame(["watched_tool"], $watcher->poll());
            self::assertSame(
                "v2",
                $this->runRegistryTool($registry, "watched_tool"),
            );

            unlink($toolPath);
            self::assertSame(["watched_tool"], $watcher->poll());
            self::assertNull($registry->get("watched_tool"));

            $watcher->stop();
        } finally {
            @unlink($ignoredPath);
            $this->removeDirectory($directory);
        }
    }

    public function testWatcherCanStopViaCallbackDuringStartLoop(): void
    {
        $directory = $this->temporaryDirectory();
        $toolsDirectory = $directory . DIRECTORY_SEPARATOR . "tools";
        mkdir($toolsDirectory);
        $toolPath = $toolsDirectory . DIRECTORY_SEPARATOR . "callback_tool.php";
        file_put_contents($toolPath, $this->toolFile("callback_tool", "v1"));

        $registry = new ToolRegistry();
        $calls = 0;
        $watcher = null;
        $watcher = new ToolWatcher(
            $registry,
            directories: [$toolsDirectory],
            pollIntervalMilliseconds: 0,
            onChange: static function () use (&$calls, &$watcher): void {
                $calls++;
                $watcher?->stop();
            },
        );

        try {
            file_put_contents($toolPath, $this->toolFile("callback_tool", "v2"));
            $watcher->start();
            self::assertSame(1, $calls);
        } finally {
            @unlink($toolPath);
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
    "Watched tool.",
    ["type" => "object"],
    static fn(): string => "$value",
);
PHP;
    }

    private function runRegistryTool(ToolRegistry $registry, string $toolName): string
    {
        $tool = $registry->get($toolName);
        self::assertNotNull($tool);
        $generator = $tool->stream(
            new ToolContext(
                new ToolUseBlock($toolName, "tool-1", []),
                new Agent(new AgentConfig(new ScriptedModel([Events::text("ok")]))),
                new StateStore(),
            ),
        );
        iterator_to_array($generator, false);

        return $generator->getReturn()->content[0]->text;
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid(
            "strands-tool-watcher-",
            true,
        );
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
}
