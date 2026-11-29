<?php

declare(strict_types=1);

namespace Strands\Harness\Internal;

/** @internal Loads trusted PHP module files at the explicit runtime conversion boundary. */
final class PhpModuleResolver
{
    /** @var array<string, mixed> */
    private static array $modules = [];

    public function __invoke(\stdClass $reference, string $baseDir): mixed
    {
        $module = $reference->module ?? null;
        $export = $reference->export ?? 'default';
        if (!is_string($module) || !is_string($export)) {
            throw new \InvalidArgumentException('A module reference requires a file path and an optional export name.');
        }
        if (isset($reference->language) || strtolower(pathinfo($module, PATHINFO_EXTENSION)) !== 'php') {
            throw new \LogicException(sprintf('Module "%s" needs a resolver for its runtime. The native resolver loads local .php files.', $module));
        }
        $resolved = realpath((new Paths($baseDir))->resolve($module));
        if ($resolved === false || !is_file($resolved)) {
            throw new \InvalidArgumentException(sprintf('Module file "%s" could not be found.', $module));
        }
        if (!array_key_exists($resolved, self::$modules)) {
            self::$modules[$resolved] = self::includeFile($resolved);
        }
        $value = self::$modules[$resolved];
        if (is_array($value) && array_key_exists($export, $value)) {
            return $value[$export];
        }
        if ($export === 'default') {
            return ($reference->kind ?? null) === 'subagent' && is_array($value) && array_key_exists('agent', $value)
                ? $value['agent'] : $value;
        }

        throw new \InvalidArgumentException(sprintf('Module "%s" does not export "%s".', $module, $export));
    }

    private static function includeFile(string $path): mixed
    {
        return require $path;
    }
}
