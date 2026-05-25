<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Tools\ToolLoader;

final class ToolLoaderCoverageTest extends TestCase
{
    public function testLoadToolsFromStringSupportsCallablesFileSelectorsAndAliases(): void
    {
        $trimTool = ToolLoader::loadToolFromString("trim");
        self::assertSame("trim", $trimTool->name());

        $directory = $this->temporaryDirectory();
        $homeDirectory = $directory . DIRECTORY_SEPARATOR . "home";
        mkdir($homeDirectory);
        $file = $homeDirectory . DIRECTORY_SEPARATOR . "selector_tools.php";
        file_put_contents(
            $file,
            ltrim(
                <<<'PHP'
                <?php

                declare(strict_types=1);

                use Strands\Tools\FunctionTool;

                return [
                    new FunctionTool(
                        "alpha_selector",
                        "Alpha selector tool.",
                        ["type" => "object"],
                        static fn(): string => "alpha",
                    ),
                    new FunctionTool(
                        "beta_selector",
                        "Beta selector tool.",
                        ["type" => "object"],
                        static fn(): string => "beta",
                    ),
                ];
                PHP
                ,
            ),
        );

        $previousHome = getenv("HOME");
        putenv("HOME=" . $homeDirectory);

        try {
            self::assertSame(
                $file,
                ToolLoader::expandPath("~/selector_tools.php"),
            );

            $selected = ToolLoader::loadToolsFromString(
                "~/selector_tools.php:beta_selector",
            );
            self::assertCount(1, $selected);
            self::assertSame("beta_selector", $selected[0]->name());

            self::assertSame(
                "alpha_selector",
                ToolLoader::loadTool($file, "alpha_selector")->name(),
            );
            self::assertSame(
                "beta_selector",
                ToolLoader::loadPhpTool($file, "beta_selector")->name(),
            );
            self::assertCount(2, ToolLoader::loadPhpTools($file));
            self::assertCount(2, ToolLoader::loadTools($file));
        } finally {
            if ($previousHome === false) {
                putenv("HOME");
            } else {
                putenv("HOME=" . $previousHome);
            }

            @unlink($file);
            @rmdir($homeDirectory);
            @rmdir($directory);
        }
    }

    public function testLoadToolsFromFilePathNormalizesNestedCandidates(): void
    {
        $directory = $this->temporaryDirectory();
        $suffix = $this->uniqueSuffix();
        $callableFunction = "generated_loader_callable_" . strtolower($suffix);
        $classString = "GeneratedLoaderClassString" . $suffix;
        $objectClass = "GeneratedLoaderObjectCallable" . $suffix;
        $file = $directory . DIRECTORY_SEPARATOR . "nested_candidates.php";
        file_put_contents(
            $file,
            str_replace(
                [
                    "__CALLABLE_FUNCTION__",
                    "__CLASS_STRING__",
                    "__OBJECT_CLASS__",
                ],
                [$callableFunction, $classString, $objectClass],
                ltrim(
                    <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    use Strands\Tools\FunctionTool;

                    function __CALLABLE_FUNCTION__(string $value): string
                    {
                        return $value;
                    }

                    final class __CLASS_STRING__
                    {
                        public function __invoke(string $value): string
                        {
                            return strtoupper($value);
                        }
                    }

                    final class __OBJECT_CLASS__
                    {
                        public function __invoke(string $value): string
                        {
                            return strtolower($value);
                        }
                    }

                    return [
                        new FunctionTool(
                            "explicit_nested_tool",
                            "Explicit nested tool.",
                            ["type" => "object"],
                            static fn(): string => "explicit",
                        ),
                        [
                            "__CALLABLE_FUNCTION__",
                            __CLASS_STRING__::class,
                            new __OBJECT_CLASS__(),
                            123,
                        ],
                    ];
                    PHP
                    ,
                ),
            ),
        );

        try {
            $tools = ToolLoader::loadToolsFromFilePath($file);
            $names = array_map(
                static fn(object $tool): string => $tool->name(),
                $tools,
            );
            sort($names, SORT_STRING);

            self::assertSame(
                [
                    "explicit_nested_tool",
                    $callableFunction,
                    strtolower($classString),
                    strtolower($objectClass),
                ],
                $names,
            );
        } finally {
            @unlink($file);
            @rmdir($directory);
        }
    }

    public function testLoadToolsFromFilePathDiscoversNewSymbolsWhenReturnValueIsEmpty(): void
    {
        $directory = $this->temporaryDirectory();
        $suffix = $this->uniqueSuffix();
        $namespace = "Strands\\Tests\\Generated\\ToolLoader" . $suffix;
        $functionShortName = "discovered_function_" . strtolower($suffix);
        $classShortName = "DiscoveredInvoker" . $suffix;
        $file = $directory . DIRECTORY_SEPARATOR . "discover_symbols.php";
        file_put_contents(
            $file,
            str_replace(
                ["__NAMESPACE__", "__FUNCTION__", "__CLASS__"],
                [$namespace, $functionShortName, $classShortName],
                ltrim(
                    <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace __NAMESPACE__;

                    function __FUNCTION__(string $value): string
                    {
                        return $value;
                    }

                    final class __CLASS__
                    {
                        public function __invoke(string $value): string
                        {
                            return $value;
                        }
                    }

                    return null;
                    PHP
                    ,
                ),
            ),
        );

        try {
            $tools = ToolLoader::loadToolsFromFilePath($file);
            $names = array_map(
                static fn(object $tool): string => $tool->name(),
                $tools,
            );
            sort($names, SORT_STRING);

            self::assertSame(
                [$functionShortName, strtolower($classShortName)],
                $names,
            );
        } finally {
            @unlink($file);
            @rmdir($directory);
        }
    }

    public function testToolLoaderRejectsUnsupportedUndiscoverableAndMissingSources(): void
    {
        $directory = $this->temporaryDirectory();
        $unsupported = $directory . DIRECTORY_SEPARATOR . "tool.txt";
        file_put_contents($unsupported, "not php");

        try {
            ToolLoader::resolveFilePath(
                $directory . DIRECTORY_SEPARATOR . "missing.php",
            );
            self::fail("Expected missing tool file to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString(
                "Tool file not found",
                $exception->getMessage(),
            );
        }

        try {
            ToolLoader::loadToolsFromFilePath($unsupported);
            self::fail("Expected unsupported tool file type to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString(
                "Unsupported tool file type",
                $exception->getMessage(),
            );
        }

        $emptyFile = $directory . DIRECTORY_SEPARATOR . "empty.php";
        file_put_contents(
            $emptyFile,
            ltrim(
                <<<'PHP'
                <?php

                declare(strict_types=1);

                return 1;
                PHP
                ,
            ),
        );

        try {
            ToolLoader::loadToolsFromFilePath($emptyFile);
            self::fail("Expected empty tool file to throw.");
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString(
                "No tools found",
                $exception->getMessage(),
            );
        }

        $constructorFile = $directory . DIRECTORY_SEPARATOR . "constructor.php";
        $className = "GeneratedLoaderNeedsArgs" . $this->uniqueSuffix();
        file_put_contents(
            $constructorFile,
            str_replace(
                "__CLASS__",
                $className,
                ltrim(
                    <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    final class __CLASS__
                    {
                        public function __construct(string $name)
                        {
                        }

                        public function __invoke(string $value): string
                        {
                            return $value;
                        }
                    }

                    return __CLASS__::class;
                    PHP
                    ,
                ),
            ),
        );

        try {
            ToolLoader::loadToolsFromFilePath($constructorFile);
            self::fail("Expected non-instantiable tool candidate to throw.");
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString(
                "No tools found",
                $exception->getMessage(),
            );
        }

        try {
            ToolLoader::loadToolsFromString(
                "definitely_missing_tool_target_" . $this->uniqueSuffix(),
            );
            self::fail("Expected invalid tool string to throw.");
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString(
                "is not a valid PHP tool string",
                $exception->getMessage(),
            );
        } finally {
            @unlink($unsupported);
            @unlink($emptyFile);
            @unlink($constructorFile);
            @rmdir($directory);
        }
    }

    private function temporaryDirectory(): string
    {
        $directory =
            sys_get_temp_dir() .
            DIRECTORY_SEPARATOR .
            uniqid("strands-tool-loader-", true);
        if (!mkdir($directory) && !is_dir($directory)) {
            throw new \RuntimeException(
                sprintf("Unable to create temporary directory: %s", $directory),
            );
        }

        return $directory;
    }

    private function uniqueSuffix(): string
    {
        return bin2hex(random_bytes(4));
    }
}
