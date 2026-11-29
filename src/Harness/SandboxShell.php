<?php

declare(strict_types=1);

namespace Strands\Harness;

use Strands\Agent\CancellationSignal;
use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\Sandbox;
use WeakMap;

/** @internal */
final class SandboxShell
{
    /** @var WeakMap<Sandbox, bool>|null */
    private static ?WeakMap $powerShell = null;

    public static function isPowerShell(Sandbox $sandbox, ?CancellationSignal $signal = null): bool
    {
        $known = self::$powerShell ??= new WeakMap();
        if (isset($known[$sandbox])) {
            return $known[$sandbox];
        }

        $probe = $sandbox->execute('echo "${PSEdition}"', new ExecuteOptions(timeout: 30, signal: $signal));
        if ($probe->exitCode !== 0) {
            return false;
        }

        return $known[$sandbox] = in_array(trim($probe->stdout), ['Desktop', 'Core'], true);
    }
}
