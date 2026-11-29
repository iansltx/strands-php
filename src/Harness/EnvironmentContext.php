<?php

declare(strict_types=1);

namespace Strands\Harness;

use Strands\Agent\Agent;
use Strands\Injection\InjectionContext;
use Strands\Models\Model;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;
use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\Sandbox;
use Strands\VendedPlugins\ContextInjector;

final readonly class EnvironmentContext implements Plugin, RuntimePlugin
{
    private const array SKIP_DIRECTORIES = ['node_modules', 'dist', 'build', 'target', '__pycache__', 'venv', 'site-packages', 'vendor'];

    public function __construct(private string $pluginName = 'strands:environment')
    {
    }

    public function name(): string
    {
        return $this->pluginName;
    }

    public function decorateModel(Model $model): Model
    {
        return $model;
    }

    public function initialize(Agent $agent): void
    {
        $environment = null;
        (new ContextInjector(static function (InjectionContext $context) use (&$environment): string {
            $environment ??= self::gather($context->agent->sandbox());
            [$platform, $cwd, $shell, $instructions, $agents, $readmes] = $environment;
            $lines = $platform === null ? [] : ['Platform: ' . $platform];
            if ($shell === 'PowerShell') {
                $lines[] = 'Shell: PowerShell';
            }
            $lines[] = 'Date: ' . date('Y-m-d');
            if ($cwd !== null) {
                $lines[] = 'Working directory: ' . $cwd;
            }
            $sections = ["<environment>\n" . implode("\n", $lines) . "\n</environment>"];
            if ($instructions !== null && $instructions !== '') {
                $sections[] = "<AGENTS.md>\n" . $instructions . "\n</AGENTS.md>";
            }
            if ($agents !== []) {
                $sections[] = 'Other AGENTS.md files nearby (read as needed): ' . implode(', ', $agents);
            }
            if ($readmes !== []) {
                $sections[] = 'README files nearby (read as needed): ' . implode(', ', $readmes);
            }

            return "<system-reminder>\n" . implode("\n\n", $sections) . "\n</system-reminder>";
        }, $this->pluginName . ':injector'))->initialize($agent);
    }

    /** @return array{?string, ?string, ?string, ?string, list<string>, list<string>} */
    private static function gather(Sandbox $sandbox): array
    {
        try {
            $isPowerShell = SandboxShell::isPowerShell($sandbox);
        } catch (\Throwable) {
            $isPowerShell = false;
        }
        $platform = self::probe($sandbox, $isPowerShell ? "if (\$IsLinux -or \$IsMacOS) { uname -s } else { 'Windows' }" : 'uname -s');
        $cwd = self::probe($sandbox, 'echo "$PWD"');
        try {
            $instructions = $sandbox->readText('AGENTS.md');
            if (preg_match('/^.{0,16000}/us', $instructions, $match) !== 1) {
                $instructions = null;
            } elseif (strlen($match[0]) < strlen($instructions)) {
                $instructions = $match[0] . "\n… (truncated, read the full file for the rest)";
            }
        } catch (\Throwable) {
            $instructions = null;
        }

        $found = [];
        self::discover($sandbox, '', 2, $found);
        sort($found, SORT_STRING);
        $agents = $readmes = [];
        foreach ($found as $file) {
            if (basename($file) === 'README.md') {
                $readmes[] = $file;
            } elseif ($file !== 'AGENTS.md') {
                $agents[] = $file;
            }
        }

        return [$platform, $cwd, $isPowerShell ? 'PowerShell' : null, $instructions, $agents, $readmes];
    }

    private static function probe(Sandbox $sandbox, string $command): ?string
    {
        try {
            $result = $sandbox->execute($command, new ExecuteOptions(timeout: 5.0));
        } catch (\Throwable) {
            return null;
        }
        $text = trim($result->stdout);

        return $result->exitCode === 0 && $text !== '' ? rtrim(explode("\n", $text, 2)[0]) : null;
    }

    /** @param list<string> $found */
    private static function discover(Sandbox $sandbox, string $directory, int $depth, array &$found): void
    {
        try {
            $files = $sandbox->listFiles($directory === '' ? '.' : $directory);
        } catch (\Throwable) {
            return;
        }
        foreach ($files as $file) {
            if (str_starts_with($file->name, '.') || str_contains($file->name, '/')) {
                continue;
            }
            $path = $directory === '' ? $file->name : $directory . '/' . $file->name;
            if ($file->isDir === true) {
                if ($depth > 0 && !in_array($file->name, self::SKIP_DIRECTORIES, true)) {
                    self::discover($sandbox, $path, $depth - 1, $found);
                }
            } elseif ($file->name === 'AGENTS.md' || $file->name === 'README.md') {
                $found[] = $path;
            }
        }
    }
}
