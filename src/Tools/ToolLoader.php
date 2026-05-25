<?php

declare(strict_types=1);

namespace Strands\Tools;

use ReflectionClass;
use Throwable;

final class ToolLoader
{
    /** @return list<Tool> */
    public static function loadToolsFromString(string $toolString): array
    {
        $path = self::expandPath($toolString);
        if (is_file($path)) {
            return self::loadToolsFromFilePath($path);
        }

        if (is_callable($toolString)) {
            return [FunctionTool::fromCallable($toolString)];
        }

        if (class_exists($toolString)) {
            $tool = self::toolFromClassName($toolString);
            if ($tool instanceof Tool) {
                return [$tool];
            }
        }

        if (
            str_contains($toolString, ":") &&
            !str_contains($toolString, "::")
        ) {
            [$source, $targetName] = explode(":", $toolString, 2);
            $sourcePath = self::expandPath($source);
            if (is_file($sourcePath)) {
                return self::loadToolsFromFilePath($sourcePath, $targetName);
            }
        }

        throw new \InvalidArgumentException(
            sprintf(
                'Tool string "%s" is not a valid PHP tool string.',
                $toolString,
            ),
        );
    }

    public static function loadToolFromString(string $toolString): Tool
    {
        $tools = self::loadToolsFromString($toolString);
        if ($tools === []) {
            throw new \RuntimeException(
                sprintf('No tools found in "%s".', $toolString),
            );
        }

        return $tools[0];
    }

    /** @return list<Tool> */
    public static function loadToolsFromFilePath(
        string $toolPath,
        ?string $toolName = null,
    ): array {
        $absolutePath = self::resolveFilePath($toolPath);
        if (strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION)) !== "php") {
            throw new \InvalidArgumentException(
                sprintf("Unsupported tool file type: %s", $absolutePath),
            );
        }

        $functionsBefore = get_defined_functions()["user"];
        $classesBefore = get_declared_classes();
        $loadedValue = self::requireFile($absolutePath);

        $tools = self::toolsFromLoadedValue($loadedValue, $toolName);
        if ($tools === []) {
            $tools = self::discoverNewTools(
                $functionsBefore,
                $classesBefore,
                $toolName,
            );
        }

        $tools = self::filterByToolName($tools, $toolName);
        if ($tools === []) {
            throw new \RuntimeException(
                sprintf("No tools found in %s.", $absolutePath),
            );
        }

        return $tools;
    }

    public static function loadToolFromFilePath(
        string $toolPath,
        ?string $toolName = null,
    ): Tool {
        return self::loadToolsFromFilePath($toolPath, $toolName)[0];
    }

    /** @return list<Tool> */
    public static function loadPhpTools(
        string $toolPath,
        ?string $toolName = null,
    ): array {
        return self::loadToolsFromFilePath($toolPath, $toolName);
    }

    public static function loadPhpTool(
        string $toolPath,
        ?string $toolName = null,
    ): Tool {
        return self::loadToolFromFilePath($toolPath, $toolName);
    }

    /** @return list<Tool> */
    public static function loadTools(
        string $toolPath,
        ?string $toolName = null,
    ): array {
        return self::loadToolsFromFilePath($toolPath, $toolName);
    }

    public static function loadTool(
        string $toolPath,
        ?string $toolName = null,
    ): Tool {
        return self::loadToolFromFilePath($toolPath, $toolName);
    }

    public static function expandPath(string $path): string
    {
        if ($path === "~" || str_starts_with($path, "~/")) {
            $home = getenv("HOME");
            if (is_string($home) && $home !== "") {
                return $home . substr($path, 1);
            }
        }

        return $path;
    }

    public static function resolveFilePath(string $toolPath): string
    {
        $expandedPath = self::expandPath($toolPath);
        $absolutePath = realpath($expandedPath);
        if ($absolutePath === false || !is_file($absolutePath)) {
            throw new \InvalidArgumentException(
                sprintf("Tool file not found: %s", $expandedPath),
            );
        }

        return $absolutePath;
    }

    private static function requireFile(string $absolutePath): mixed
    {
        return (static function (string $path): mixed {
            return require $path;
        })($absolutePath);
    }

    /**
     * @param mixed $loadedValue
     * @return list<Tool>
     */
    private static function toolsFromLoadedValue(
        mixed $loadedValue,
        ?string $toolName,
    ): array {
        if ($loadedValue === null || $loadedValue === 1) {
            return [];
        }

        return self::normalizeCandidates($loadedValue, $toolName);
    }

    /**
     * @param mixed $candidate
     * @return list<Tool>
     */
    private static function normalizeCandidates(
        mixed $candidate,
        ?string $toolName,
    ): array {
        if (is_iterable($candidate) && !is_callable($candidate)) {
            $tools = [];
            foreach ($candidate as $nestedCandidate) {
                $nestedTools = self::normalizeCandidates(
                    $nestedCandidate,
                    $toolName,
                );
                foreach ($nestedTools as $tool) {
                    $tools[] = $tool;
                }
            }

            return $tools;
        }

        $tool = self::normalizeCandidate($candidate, $toolName);

        return $tool instanceof Tool ? [$tool] : [];
    }

    private static function normalizeCandidate(
        mixed $candidate,
        ?string $toolName,
    ): ?Tool {
        if ($candidate instanceof Tool) {
            return $candidate;
        }

        if (is_callable($candidate)) {
            return FunctionTool::fromCallable($candidate, $toolName);
        }

        if (is_string($candidate) && class_exists($candidate)) {
            return self::toolFromClassName($candidate, $toolName);
        }

        if (is_object($candidate)) {
            return self::toolFromObject($candidate, $toolName);
        }

        return null;
    }

    private static function toolFromClassName(
        string $className,
        ?string $toolName = null,
    ): ?Tool {
        if (!class_exists($className)) {
            return null;
        }

        /** @var class-string $className */
        try {
            $reflection = new ReflectionClass($className);
            if (!$reflection->isInstantiable()) {
                return null;
            }

            $constructor = $reflection->getConstructor();
            if (
                $constructor !== null &&
                $constructor->getNumberOfRequiredParameters() > 0
            ) {
                return null;
            }

            $instance = $reflection->newInstance();

            return self::toolFromObject($instance, $toolName);
        } catch (Throwable) {
            return null;
        }
    }

    private static function toolFromObject(
        object $object,
        ?string $toolName,
    ): ?Tool {
        if ($object instanceof Tool) {
            return $object;
        }

        if (is_callable($object)) {
            return FunctionTool::fromCallable($object, $toolName);
        }

        return null;
    }

    /**
     * @param list<string> $functionsBefore
     * @param list<class-string> $classesBefore
     * @return list<Tool>
     */
    private static function discoverNewTools(
        array $functionsBefore,
        array $classesBefore,
        ?string $toolName,
    ): array {
        $tools = [];
        $functionsAfter = get_defined_functions()["user"];
        $newFunctions = array_values(
            array_diff($functionsAfter, $functionsBefore),
        );
        foreach ($newFunctions as $functionName) {
            if (!is_string($functionName)) {
                continue;
            }

            if (
                $toolName !== null &&
                self::shortSymbolName($functionName) !== $toolName
            ) {
                continue;
            }

            if (is_callable($functionName)) {
                $tools[] = FunctionTool::fromCallable(
                    $functionName,
                    $toolName ?? self::shortSymbolName($functionName),
                );
            }
        }

        $newClasses = array_values(
            array_diff(get_declared_classes(), $classesBefore),
        );
        foreach ($newClasses as $className) {
            if (!is_string($className)) {
                continue;
            }

            if (
                $toolName !== null &&
                self::shortSymbolName($className) !== $toolName
            ) {
                continue;
            }

            $tool = self::toolFromClassName($className, $toolName);
            if ($tool instanceof Tool) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    /**
     * @param list<Tool> $tools
     * @return list<Tool>
     */
    private static function filterByToolName(
        array $tools,
        ?string $toolName,
    ): array {
        if ($toolName === null || $toolName === "") {
            return $tools;
        }

        return array_values(
            array_filter(
                $tools,
                static fn(Tool $tool): bool => $tool->name() === $toolName,
            ),
        );
    }

    private static function shortSymbolName(string $symbolName): string
    {
        $parts = explode("\\", $symbolName);

        return (string) end($parts);
    }
}
