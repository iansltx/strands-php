<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Tools\FunctionTool;
use Strands\Tools\InvalidToolUseNameException;
use Strands\Tools\SchemaValidator;
use Strands\Tools\StaticToolProvider;
use Strands\Tools\ToolHelpers;
use Strands\Tools\ToolLoader;
use Strands\Tools\ToolRegistry;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolUseValidator;
use Strands\Tools\ToolWatcher;

final class ToolsUtilityParityTest extends TestCase
{
    public function testToolUseNameValidationThrowsDedicatedException(): void
    {
        ToolUseValidator::validate(new ToolUseBlock("valid_tool-1", "tool-1", []));

        $this->expectException(InvalidToolUseNameException::class);
        ToolUseValidator::validate(["name" => "bad name", "toolUseId" => "tool-2"]);
    }

    public function testSchemaAndToolSpecNormalizationMatchesPythonShape(): void
    {
        $schema = SchemaValidator::normalizeSchema([
            "properties" => [
                "implicit" => [],
                "fallback" => "not-a-schema",
                "nested" => [
                    "type" => "object",
                    "properties" => ["child" => []],
                ],
                "reference" => ['$ref' => "#/defs/Reference"],
                "choice" => ["oneOf" => [["type" => "string"]]],
            ],
        ]);

        self::assertSame("object", $schema["type"]);
        self::assertSame([], $schema["required"]);
        self::assertSame("string", $schema["properties"]["implicit"]["type"]);
        self::assertSame("Property implicit", $schema["properties"]["implicit"]["description"]);
        self::assertSame("string", $schema["properties"]["fallback"]["type"]);
        self::assertSame([], $schema["properties"]["nested"]["required"]);
        self::assertSame(['$ref' => "#/defs/Reference"], $schema["properties"]["reference"]);
        self::assertArrayNotHasKey("type", $schema["properties"]["choice"]);
        self::assertSame("Property choice", $schema["properties"]["choice"]["description"]);

        $normalizedSpec = SchemaValidator::validateToolSpec([
            "name" => "lookup",
            "description" => "Lookup records.",
            "inputSchema" => ["properties" => ["query" => []]],
        ]);

        self::assertSame("lookup", $normalizedSpec["name"]);
        self::assertSame(
            "string",
            $normalizedSpec["inputSchema"]["json"]["properties"]["query"]["type"],
        );

        $toolSpec = new ToolSpec(
            "lookup_again",
            "Lookup again.",
            ["properties" => ["query" => []]],
        );
        self::assertArrayHasKey("json", $toolSpec->normalized()["inputSchema"]);
    }

    public function testToolLoaderLoadsPhpFileAndRegistryAcceptsToolStrings(): void
    {
        $directory = $this->temporaryDirectory();
        $file = $directory . DIRECTORY_SEPARATOR . "loaded_file_tool.php";
        file_put_contents(
            $file,
            <<<'PHP'
<?php

declare(strict_types=1);

use Strands\Tools\FunctionTool;

return new FunctionTool(
    "loaded_file_tool",
    "Loaded from a PHP file.",
    ["type" => "object", "properties" => ["name" => ["type" => "string"]]],
    static fn(array $input): string => "Hello " . $input["name"],
);
PHP,
        );

        try {
            $tools = ToolLoader::loadToolsFromFilePath($file);
            self::assertCount(1, $tools);
            self::assertSame("loaded_file_tool", $tools[0]->name());

            $registry = new ToolRegistry([$file]);
            self::assertNotNull($registry->get("loaded_file_tool"));
            self::assertArrayHasKey("loaded_file_tool", $registry->dynamicTools());
        } finally {
            @unlink($file);
            @rmdir($directory);
        }
    }

    public function testProviderLifecycleTracksAndRemovesConsumers(): void
    {
        $tool = new FunctionTool(
            "provided_lifecycle",
            "Provided lifecycle tool.",
            ["type" => "object"],
            static fn(): string => "ok",
        );
        $provider = new StaticToolProvider([$tool]);
        $registry = new ToolRegistry([$provider]);

        self::assertSame([$registry->registryId()], $provider->consumers());
        self::assertSame($tool, $registry->get("provided_lifecycle"));

        $registry->removeProvider($provider);
        self::assertSame([], $provider->consumers());
        self::assertNull($registry->get("provided_lifecycle"));
    }

    public function testPollingToolWatcherReportsFileChangesWithoutNativeExtensions(): void
    {
        $directory = $this->temporaryDirectory();
        $registry = new ToolRegistry();
        $changes = [];
        $watcher = new ToolWatcher(
            $registry,
            directories: [$directory],
            pollIntervalMilliseconds: 0,
            onChange: static function (
                string $toolName,
                string $path,
                ToolRegistry $changedRegistry,
            ) use (
                &$changes,
                $registry
            ): void {
                self::assertSame($registry, $changedRegistry);
                $changes[] = [$toolName, is_file($path)];
            },
        );

        $file = $directory . DIRECTORY_SEPARATOR . "watched.php";
        file_put_contents($file, "<?php\nreturn [];\n");

        try {
            self::assertSame(["watched"], $watcher->poll());
            self::assertSame([["watched", true]], $changes);

            unlink($file);
            self::assertSame(["watched"], $watcher->poll());
            self::assertSame(
                [["watched", true], ["watched", false]],
                $changes,
            );
        } finally {
            @unlink($file);
            @rmdir($directory);
        }
    }

    public function testSmallToolHelpersProvideNoopAndInterruptedResults(): void
    {
        $noop = ToolHelpers::noopTool();
        self::assertSame("noop", $noop->name());
        self::assertSame(
            "This is a fake tool that MUST be completely ignored.",
            $noop->description(),
        );

        $results = ToolHelpers::generateMissingToolResultContent(["tool-1"]);
        self::assertCount(1, $results);
        self::assertInstanceOf(ToolResultBlock::class, $results[0]);
        self::assertSame("tool-1", $results[0]->toolUseId);
        self::assertSame("error", $results[0]->status);
        self::assertInstanceOf(TextBlock::class, $results[0]->content[0]);
        self::assertSame("Tool was interrupted.", $results[0]->content[0]->text);
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid(
            "strands-tools-",
            true,
        );
        if (!mkdir($directory) && !is_dir($directory)) {
            throw new \RuntimeException(
                sprintf("Unable to create temporary directory: %s", $directory),
            );
        }

        return $directory;
    }
}
