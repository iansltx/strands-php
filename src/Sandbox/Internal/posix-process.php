<?php

declare(strict_types=1);

// This launcher runs with -n and an empty startup environment. The actual target
// receives its own environment through fd 4, never through PHP's ini startup.
$statusFile = @fopen('php://fd/3', 'wb');
if ($statusFile === false) {
    fwrite(STDERR, "Unable to open sandbox launch-status descriptor\n");
    exit(126);
}
$report = static function (string $kind, int $code, string $message) use ($statusFile): never {
    fwrite($statusFile, json_encode([
        'kind' => $kind,
        'code' => $code,
        'message' => $message,
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    fflush($statusFile);
    exit(126);
};
$environmentFile = @fopen('php://fd/4', 'rb');
if ($environmentFile === false) {
    $report('launch', 0, 'Unable to open target environment descriptor');
}
$serialized = stream_get_contents($environmentFile);
fclose($environmentFile);
$environment = $serialized === false ? false : unserialize($serialized, ['allowed_classes' => false]);
if (!is_array($environment)) {
    $report('launch', 0, 'Invalid target environment');
}
foreach ($environment as $key => $value) {
    if (!is_string($key) || !is_string($value)) {
        $report('launch', 0, 'Invalid target environment entry');
    }
}
if (!function_exists('posix_setsid')) {
    $report('launch', 0, 'POSIX must be built into PHP CLI or available as posix.' . PHP_SHLIB_SUFFIX . ' in extension_dir');
}
// Create a session before launching children, without a Linux-only setsid binary.
if (posix_setsid() === -1) {
    $report('launch', posix_get_last_error(), 'Unable to create the sandbox process session');
}
$command = array_slice($argv ?? [], 1);
$program = array_shift($command);
if ($program === null) {
    $report('launch', 0, 'Missing target program');
}
fwrite($statusFile, "ready\n");
fflush($statusFile);
if (function_exists('pcntl_exec')) {
    @pcntl_exec($program, $command, $environment);
    $code = pcntl_get_last_error();
    $report('exec', $code, posix_strerror($code));
}

// A successfully exec'd app replaces this shell, so its exit 126/127 cannot
// report a launch error. macOS bash-as-sh can bypass EXIT traps on exec failure:
// leave POSIX mode and enable execfail there, then handle failure explicitly.
$script = <<<'SH'
report_exec_failure() {
    code=$?
    trap - 0
    errno=0
    if [ "$code" -eq 127 ]; then errno=2; fi
    printf '{"kind":"exec","code":%s,"message":"exec failed (shell exit %s)"}\n' "$errno" "$code" >&3
    exit 126
}
if command -v shopt >/dev/null 2>&1; then
    set +o posix
    shopt -s execfail
fi
trap report_exec_failure 0
exec "$@"
report_exec_failure
SH;
$child = @proc_open(
    ['/bin/sh', '-c', $script, 'strands-exec', $program, ...$command],
    [0 => STDIN, 1 => STDOUT, 2 => STDERR, 3 => $statusFile],
    $unused,
    env_vars: $environment,
);
if (!is_resource($child)) {
    $report('launch', 0, 'Unable to start target exec wrapper');
}
do {
    $status = proc_get_status($child);
    if ($status['running']) {
        usleep(5_000);
    }
} while ($status['running']);
proc_close($child);
exit($status['signaled'] ? 128 + $status['termsig'] : max(0, $status['exitcode']));
