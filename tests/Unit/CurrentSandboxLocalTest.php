<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\CancellationToken;
use Strands\Sandbox\AbstractSandbox;
use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\ExecutionResult;
use Strands\Sandbox\FileInfo;
use Strands\Sandbox\Internal\Utf8Decoder;
use Strands\Sandbox\Internal\WindowsShell;
use Strands\Sandbox\NotASandboxLocalEnvironment;
use Strands\Sandbox\OutputFile;
use Strands\Sandbox\PosixShell;
use Strands\Sandbox\PosixShellSandbox;
use Strands\Sandbox\Sandbox;
use Strands\Sandbox\SandboxAbortError;
use Strands\Sandbox\SandboxError;
use Strands\Sandbox\SandboxPathNotFoundError;
use Strands\Sandbox\SandboxTimeoutError;
use Strands\Sandbox\StreamChunk;
use Strands\Sandbox\StreamProcess;
use Strands\Sandbox\StreamProcessOptions;
use Strands\Sandbox\StreamType;
use Strands\Tests\Fixtures\CurrentSandboxLocalProtocolSandbox;
use Strands\Tests\Fixtures\CurrentSandboxLocalRecordingRunner;
use Strands\Tests\Fixtures\CurrentSandboxLocalShell;

use function Amp\async;
use function Amp\delay;

final class CurrentSandboxLocalTest extends TestCase
{
    private string $directory;
    private string $originalDirectory;

    protected function setUp(): void
    {
        $cwd = getcwd();
        self::assertNotFalse($cwd);
        $this->originalDirectory = $cwd;
        $this->directory = sys_get_temp_dir() . '/strands-current-sandbox-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->directory, 0700));
    }

    protected function tearDown(): void
    {
        chdir($this->originalDirectory);
        $this->removeDirectory($this->directory);
    }

    public function testTypedCoreAndConvenienceMethodsMatchTheStreamContract(): void
    {
        $artifact = new OutputFile('plot.bin', "\0\xff");
        $chunk = new StreamChunk('first');
        $result = new ExecutionResult(3, 'first', 'warning', [$artifact]);
        self::assertSame('streamChunk', $chunk->type());
        self::assertSame(StreamType::Stdout, $chunk->streamType);
        self::assertSame('stdout', $chunk->streamType->value);
        self::assertSame('stderr', StreamType::Stderr->value);
        self::assertSame('executionResult', $result->type());
        self::assertSame('application/octet-stream', $artifact->mimeType);
        self::assertSame("\0\xff", $result->outputFiles[0]->content);
        self::assertEquals(new FileInfo('unknown', null, null), new FileInfo('unknown'));
        foreach ([ExecuteOptions::class, ExecutionResult::class, FileInfo::class, OutputFile::class, StreamChunk::class] as $class) {
            self::assertTrue((new \ReflectionClass($class))->isReadOnly());
        }
        $sandbox = new CurrentSandboxLocalProtocolSandbox([$chunk, $result]);
        self::assertInstanceOf(Sandbox::class, $sandbox);
        self::assertInstanceOf(AbstractSandbox::class, $sandbox);
        self::assertSame([], $sandbox->getTools());
        $options = new ExecuteOptions(timeout: 1, cwd: '/test', env: ['FOO' => 'bar']);
        self::assertSame($result, $sandbox->execute('command', $options));
        self::assertSame('command', $sandbox->command);
        self::assertSame($options, $sandbox->options);
        self::assertSame($result, $sandbox->executeCode('echo 1;', 'php', $options));
        self::assertSame($options, $sandbox->options);
        self::assertStringContainsString(base64_encode('echo 1;'), $sandbox->command);
    }

    public function testMissingFinalResultsFailForBothConvenienceMethods(): void
    {
        $sandbox = new CurrentSandboxLocalProtocolSandbox([new StreamChunk('unfinished')]);
        foreach (['execute', 'executeCode'] as $method) {
            try {
                if ($method === 'execute') {
                    $sandbox->execute('x');
                } else {
                    $sandbox->executeCode('x', 'php');
                }
                self::fail('Expected a missing-result error');
            } catch (SandboxError $error) {
                self::assertStringContainsString($method . 'Streaming() did not yield an ExecutionResult', $error->getMessage());
            }
        }
    }

    public function testShellQuotingAndExportPrefixAreLiteralAndPipelineWide(): void
    {
        self::assertSame("''", PosixShell::shellQuote(''));
        self::assertSame("'it'\\''s'", PosixShell::shellQuote("it's"));
        self::assertSame("'./-file'", PosixShell::quotePath('-file'));
        self::assertSame('', PosixShell::buildShellEnvPrefix());
        self::assertSame('', PosixShell::buildShellEnvPrefix([]));
        self::assertSame("export FOO='bar' BAZ='qux' && ", PosixShell::buildShellEnvPrefix(['FOO' => 'bar', 'BAZ' => 'qux']));
        self::assertSame("export FOO='\$(whoami)' && ", PosixShell::buildShellEnvPrefix(['FOO' => '$(whoami)']));
        PosixShell::validateEnvKeys(['FOO' => '1', '_bar' => '2', 'BAZ_99' => '3']);
        foreach (['php', 'python3', 'python3.14', 'fake-lang.99', '_interpreter'] as $language) {
            PosixShell::validateLanguage($language);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidLanguages(): iterable
    {
        foreach (['', '../bin/sh', 'python -c', 'php; echo bad', "php\n", "php\nother", 'php|sh', "php\0"] as $language) {
            yield bin2hex($language) => [$language];
        }
    }

    #[DataProvider('invalidLanguages')]
    public function testLanguageValidationHappensBeforeAnyRunnerCall(string $language): void
    {
        $runner = new CurrentSandboxLocalRecordingRunner();
        $local = new NotASandboxLocalEnvironment($runner);
        try {
            $local->executeCode('x', $language);
            self::fail('Expected interpreter validation');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('invalid characters', $error->getMessage());
            self::assertSame([], $runner->calls);
        }
        $this->expectException(\InvalidArgumentException::class);
        (new CurrentSandboxLocalProtocolSandbox([]))->executeCode('x', $language);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidEnvironmentKeys(): iterable
    {
        foreach (['BAD-KEY', '', '1BAD', 'BAD=VALUE', "FOO\n", "FOO\nBAR", 'A;echo', "A\0"] as $key) {
            yield bin2hex($key) => [$key];
        }
    }

    #[DataProvider('invalidEnvironmentKeys')]
    public function testInvalidEnvironmentKeysNeverReachTheRunner(string $key): void
    {
        $runner = new CurrentSandboxLocalRecordingRunner();
        try {
            (new NotASandboxLocalEnvironment($runner))->execute('ignored', new ExecuteOptions(env: [$key => 'value']));
            self::fail('Expected environment validation');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('Invalid environment variable name', $error->getMessage());
            self::assertSame([], $runner->calls);
        }
    }

    public function testInvalidTimeoutsAndNulValuesAreRejected(): void
    {
        foreach ([-1.0, INF, NAN] as $timeout) {
            foreach ([ExecuteOptions::class, StreamProcessOptions::class] as $class) {
                try {
                    new $class(timeout: $timeout);
                    self::fail('Expected invalid timeout');
                } catch (\InvalidArgumentException $error) {
                    self::assertStringContainsString('finite, non-negative', $error->getMessage());
                }
            }
        }
        foreach (['quote', 'environment', 'argv'] as $case) {
            try {
                match ($case) {
                    'quote' => PosixShell::shellQuote("a\0b"),
                    'environment' => PosixShell::buildShellEnvPrefix(['FOO' => "a\0b"]),
                    default => iterator_to_array((new StreamProcess())->stream(PHP_BINARY, ["a\0b"])),
                };
                self::fail('Expected NUL rejection');
            } catch (\InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testLocalRunnerReceivesTheCurrentUpstreamCommandAndOptions(): void
    {
        $runner = new CurrentSandboxLocalRecordingRunner();
        $token = new CancellationToken();
        $options = new ExecuteOptions(timeout: 0.25, cwd: "it's a directory", env: ['FOO' => '$(literal)'], signal: $token);
        $local = new NotASandboxLocalEnvironment($runner);
        self::assertSame('fake', $local->execute('echo hello', $options)->stdout);
        $call = $runner->calls[0];
        self::assertInstanceOf(StreamProcessOptions::class, $call['options']);
        self::assertSame(0.25, $call['options']->timeout);
        self::assertSame($token, $call['options']->signal);
        if (PHP_OS_FAMILY === 'Windows') {
            self::assertSame('powershell.exe', $call['program']);
            self::assertSame(WindowsShell::args('echo hello'), $call['args']);
            self::assertSame($options->cwd, $call['options']->cwd);
            self::assertSame('$(literal)', $call['options']->env['FOO'] ?? null);
        } else {
            self::assertSame('sh', $call['program']);
            self::assertSame(['-c', 'echo hello'], $call['args']);
            self::assertSame($options->cwd, $call['options']->cwd);
            self::assertSame('$(literal)', $call['options']->env['FOO'] ?? null);
        }
        $code = "<?php echo '日本語 🚀'; // \$(literal) `literal`\n";
        $local->executeCode($code, 'php', $options);
        $codeCall = $runner->calls[1];
        if (PHP_OS_FAMILY === 'Windows') {
            self::assertSame('php', $codeCall['program']);
            self::assertSame([], $codeCall['args']);
            self::assertSame($code, $codeCall['options']?->input);
        } else {
            self::assertStringContainsString('base64 -d << ', $codeCall['args'][1]);
            self::assertStringContainsString(base64_encode($code), $codeCall['args'][1]);
            self::assertStringContainsString('| php', $codeCall['args'][1]);
        }
    }

    public function testNativeFilesAreBinarySafeSortedAndNotConfined(): void
    {
        $local = new NotASandboxLocalEnvironment();
        chdir($this->directory);
        $allBytes = implode('', array_map(chr(...), range(0, 255)));
        $local->writeFile("deep/it's a file.bin", $allBytes);
        self::assertSame($allBytes, $local->readFile($this->directory . "/deep/it's a file.bin"));
        $local->writeText('c.txt', 'cc');
        $local->writeText('a.txt', 'a');
        $local->writeText('b.txt', 'bbb');
        $local->writeText('.hidden', '');
        self::assertSame(['.hidden', 'a.txt', 'b.txt', 'c.txt', 'deep'], array_map(static fn(FileInfo $file): string => $file->name, $local->listFiles('.')));
        $files = $local->listFiles('.');
        self::assertEquals(new FileInfo('a.txt', false, 1), $files[1]);
        self::assertTrue($files[4]->isDir);
        self::assertIsInt($files[4]->size);
        $local->writeText('b.txt', '日本語 🚀');
        self::assertSame('日本語 🚀', $local->readText('b.txt'));
        $local->writeText('b.txt', '');
        self::assertSame('', $local->readFile('b.txt'));
        // Parent traversal is deliberately allowed: local is not storage-style confinement.
        $local->writeText('deep/../outside.txt', 'host access');
        self::assertSame('host access', $local->readText('outside.txt'));
        $local->removeFile('outside.txt');
        self::assertFileDoesNotExist($this->directory . '/outside.txt');
    }

    public function testNativeFilesystemFollowsSymlinksAndKeepsUnknownMetadata(): void
    {
        $this->requirePosix();
        $local = new NotASandboxLocalEnvironment();
        $local->writeText($this->directory . '/target', 'host');
        self::assertTrue(symlink($this->directory . '/target', $this->directory . '/link'));
        self::assertTrue(symlink($this->directory . '/absent', $this->directory . '/broken'));
        self::assertSame('host', $local->readText($this->directory . '/link'));
        $local->writeText($this->directory . '/link', 'changed');
        self::assertSame('changed', $local->readText($this->directory . '/target'));
        $files = $local->listFiles($this->directory);
        self::assertEquals(new FileInfo('broken'), $files[0]);
        self::assertEquals(new FileInfo('link', false, 7), $files[1]);
        $local->removeFile($this->directory . '/link');
        self::assertFileExists($this->directory . '/target');
        $this->expectException(SandboxPathNotFoundError::class);
        $local->listFiles($this->directory . '/broken');
    }

    public function testNativeMissingPathsAndDirectoryMisuseRaiseErrors(): void
    {
        $local = new NotASandboxLocalEnvironment();
        $local->writeText($this->directory . '/file', 'x');
        foreach (['absent', 'file', 'file/', 'file/nested'] as $path) {
            try {
                $local->listFiles($this->directory . '/' . $path);
                self::fail('Expected a missing directory');
            } catch (SandboxPathNotFoundError $error) {
                self::assertSame($this->directory . '/' . $path, $error->path);
                self::assertStringContainsString('Path not found:', $error->getMessage());
            }
        }
        foreach (['readFile', 'removeFile'] as $method) {
            try {
                $local->$method($this->directory . '/absent');
                self::fail('Expected a file operation error');
            } catch (SandboxError $error) {
                self::assertNotInstanceOf(SandboxPathNotFoundError::class, $error);
            }
        }
        foreach (['readFile', 'writeFile', 'removeFile'] as $method) {
            try {
                if ($method === 'writeFile') {
                    $local->writeFile($this->directory, 'x');
                } else {
                    $local->$method($this->directory);
                }
                self::fail('Directories are not files');
            } catch (SandboxError) {
                self::assertDirectoryExists($this->directory);
            }
        }
    }

    public function testNativeMissingClassificationDoesNotDependOnWarningHandlersOrErrno(): void
    {
        set_error_handler(static function (): bool {
            // Emulate a logger which performs I/O and consumes PHP's native warnings.
            scandir(__DIR__);
            return true;
        });
        try {
            $this->expectException(SandboxPathNotFoundError::class);
            (new NotASandboxLocalEnvironment())->listFiles($this->directory . '/absent-parent/absent');
        } finally {
            restore_error_handler();
        }
    }

    public function testNativePermissionFailureIsNotReportedAsMissing(): void
    {
        $this->requirePosix();
        $path = $this->directory . '/denied';
        mkdir($path, 0700);
        chmod($path, 0000);
        try {
            if (is_readable($path)) {
                self::markTestSkipped('The current user can bypass directory permissions');
            }
            try {
                (new NotASandboxLocalEnvironment())->listFiles($path);
                self::fail('Expected permission error');
            } catch (SandboxError $error) {
                self::assertNotInstanceOf(SandboxPathNotFoundError::class, $error);
                self::assertStringContainsString('Failed to list directory', $error->getMessage());
            }
        } finally {
            chmod($path, 0700);
        }
    }

    public function testNativePathsRejectNulBytes(): void
    {
        $local = new NotASandboxLocalEnvironment();
        foreach (['readFile', 'writeFile', 'removeFile', 'listFiles'] as $method) {
            try {
                if ($method === 'writeFile') {
                    $local->writeFile("bad\0file", 'x');
                } else {
                    $local->$method("bad\0file");
                }
                self::fail('Expected invalid path');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('NUL', $error->getMessage());
            }
        }
    }

    public function testLocalCommandsPreserveExitCodeCwdEnvironmentAndHostState(): void
    {
        $local = new NotASandboxLocalEnvironment();
        $windows = PHP_OS_FAMILY === 'Windows';
        $cwd = $this->directory . "/it's a directory";
        mkdir($cwd);
        $result = $local->execute($windows ? '(Get-Location).Path' : 'pwd', new ExecuteOptions(timeout: 2, cwd: $cwd));
        self::assertSame(0, $result->exitCode);
        self::assertSame(realpath($cwd), realpath(trim($result->stdout)));
        self::assertSame($this->originalDirectory, getcwd());
        $failed = $local->execute($windows ? "[Console]::Error.Write('oops'); exit 3" : 'printf oops >&2; exit 3', new ExecuteOptions(timeout: 2));
        self::assertSame(3, $failed->exitCode);
        self::assertSame('oops', $failed->stderr);
        $value = "it's \$(literal) `literal`; 日本語 🚀";
        $envResult = $local->execute($windows ? '[Console]::Write($env:STRANDS_CURRENT_SANDBOX_PROBE)' : 'printf %s "$STRANDS_CURRENT_SANDBOX_PROBE"', new ExecuteOptions(timeout: 2, env: ['STRANDS_CURRENT_SANDBOX_PROBE' => $value]));
        self::assertSame($value, $envResult->stdout);
        self::assertFalse(getenv('STRANDS_CURRENT_SANDBOX_PROBE'));
        chdir($this->directory);
        $local->writeText('relative.txt', 'uses host cwd, not the last execute cwd');
        self::assertFileExists($this->directory . '/relative.txt');
        self::assertFileDoesNotExist($cwd . '/relative.txt');
    }

    public function testActualCodeExecutionHandlesLiteralSourceEnvCwdAndMissingInterpreter(): void
    {
        $local = new NotASandboxLocalEnvironment();
        $value = "\$(literal) `literal` && || ' \" 日本語 🚀";
        $code = '<?php echo json_encode([getcwd(), getenv("STRANDS_CURRENT_SANDBOX_CODE"), ' . var_export($value, true) . '], JSON_THROW_ON_ERROR);';
        $result = $local->executeCode($code, 'php', new ExecuteOptions(timeout: 3, cwd: $this->directory, env: ['STRANDS_CURRENT_SANDBOX_CODE' => $value]));
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([realpath($this->directory), $value, $value], json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame([], $result->outputFiles);
        $missing = $local->executeCode('x', 'strands-current-sandbox-no-interpreter', new ExecuteOptions(timeout: 2));
        self::assertSame(127, $missing->exitCode);
        self::assertStringContainsString('not found', strtolower($missing->stderr));
    }

    public function testPosixShellFilesystemDefaultsReallyExecuteAndQuotePaths(): void
    {
        $this->requirePosix();
        $shell = new CurrentSandboxLocalShell($this->directory);
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        $name = "it's \$(literal) `literal` ; space";
        $shell->writeFile($name . '/binary', $bytes);
        self::assertSame($bytes, $shell->readFile($name . '/binary'));
        $shell->writeText('-leading-option', 'literal');
        self::assertSame('literal', $shell->readText('-leading-option'));
        $shell->writeText('.hidden', '');
        $files = $shell->listFiles('.');
        self::assertContainsEquals(new FileInfo($name, true), $files);
        self::assertContainsEquals(new FileInfo('.hidden', false), $files);
        self::assertNotContains('.', array_map(static fn(FileInfo $file): string => $file->name, $files));
        foreach ($files as $file) {
            self::assertNull($file->size);
        }
        $shell->removeFile('-leading-option');
        self::assertFileDoesNotExist($this->directory . '/-leading-option');
        $shell->writeText('text', '日本語 🚀 $(literal)');
        self::assertSame('日本語 🚀 $(literal)', $shell->readText('text'));
        $result = $shell->executeCode('<?php echo getenv("FOO");', 'php', new ExecuteOptions(timeout: 2, env: ['FOO' => '$(literal)']));
        self::assertSame('$(literal)', $result->stdout);
    }

    public function testPosixShellErrorsUseExitSentinelAndPreserveTransportFailures(): void
    {
        $shell = new CurrentSandboxLocalProtocolSandbox([new ExecutionResult(77, '', 'localized error')]);
        try {
            $shell->listFiles('missing');
            self::fail('Expected missing path sentinel');
        } catch (SandboxPathNotFoundError) {
            self::assertStringContainsString('exit 77', $shell->command);
        }
        $shell->events = [new ExecutionResult(1, '', 'permission or transport failure')];
        foreach (['readFile', 'writeFile', 'removeFile', 'listFiles'] as $method) {
            try {
                if ($method === 'writeFile') {
                    $shell->writeFile('file', 'x');
                } else {
                    $shell->$method('file');
                }
                self::fail('Expected backend failure');
            } catch (SandboxError $error) {
                self::assertNotInstanceOf(SandboxPathNotFoundError::class, $error);
                self::assertSame('permission or transport failure', $error->getMessage());
            }
        }
        $shell->events = [new ExecutionResult(0, "f\t" . base64_encode('.hidden') . "\r\nd\t" . base64_encode('dir') . "\nf\t" . base64_encode('file') . "\n", '')];
        self::assertEquals([new FileInfo('.hidden', false), new FileInfo('dir', true), new FileInfo('file', false)], $shell->listFiles('.'));
        $shell->events = [new ExecutionResult(0, "Y W\nJj\r\n", '')];
        self::assertSame('abc', $shell->readFile('file'));
        $shell->events = [new ExecutionResult(0, '!invalid base64!', '')];
        $this->expectExceptionMessage('Failed to decode base64');
        $shell->readFile('file');
    }

    public function testShellListingProtocolPreservesBinaryNamesAndRejectsMalformedRecords(): void
    {
        $shell = new CurrentSandboxLocalProtocolSandbox([new ExecutionResult(0, "f\t" . base64_encode("binary\xff\n\r") . "\n", '')]);
        self::assertEquals([new FileInfo("binary\xff\n\r", false)], $shell->listFiles('.'));
        $shell->events = [new ExecutionResult(0, '', '')];
        self::assertSame([], $shell->listFiles('.'));
        foreach (["f\t%%%\n", "x\teA==\n", "f\t\n", "f\t" . base64_encode('../bad') . "\n", "f\teA=="] as $invalid) {
            $shell->events = [new ExecutionResult(0, $invalid, '')];
            try {
                $shell->listFiles('.');
                self::fail('Expected a malformed listing error');
            } catch (SandboxError $error) {
                self::assertNotInstanceOf(SandboxPathNotFoundError::class, $error);
                self::assertStringContainsString('directory listing', $error->getMessage());
            }
        }
    }

    public function testRootExitCleansUpPipeHoldingDescendantsWithoutWaitingForEof(): void
    {
        $this->requirePosix();
        foreach ([null, 0.25] as $timeout) {
            $started = microtime(true);
            $events = iterator_to_array((new StreamProcess())->stream('sh', [
                '-c', 'sleep 1 & child=$!; printf ready; printf "%s" "$child" >&2; exit 7',
            ], new StreamProcessOptions(timeout: $timeout)));
            $result = end($events);
            self::assertInstanceOf(ExecutionResult::class, $result);
            self::assertSame(7, $result->exitCode);
            self::assertSame('ready', $result->stdout);
            self::assertLessThan(0.75, microtime(true) - $started);
            $this->assertProcessStopped((int) $result->stderr);
        }
    }

    public function testCompletedProcessDoesNotTimeOutWhenConsumerPausesPastDeadline(): void
    {
        $this->requirePosix();
        $stream = (new StreamProcess())->stream('sh', ['-c', 'printf 123'], new StreamProcessOptions(timeout: 0.5));
        self::assertEquals(new StreamChunk('123'), $stream->current());
        usleep(700_000);
        $result = null;
        for ($stream->next(); $stream->valid(); $stream->next()) {
            $result = $stream->current();
        }
        self::assertEquals(new ExecutionResult(0, '123', ''), $result);
    }

    public function testActiveProcessStillTimesOutAfterConsumerPauses(): void
    {
        $this->requirePosix();
        $stream = (new StreamProcess())->stream('sh', ['-c', 'printf ready; sleep 3'], new StreamProcessOptions(timeout: 0.5));
        self::assertEquals(new StreamChunk('ready'), $stream->current());
        usleep(700_000);
        try {
            iterator_to_array($stream);
            self::fail('Expected an active-process timeout');
        } catch (SandboxTimeoutError $error) {
            self::assertSame('ready', $error->stdout);
        }
    }

    public function testMissingCwdCannotExecuteAnyPartOfAMultiStatementCommand(): void
    {
        $this->requirePosix();
        $marker = $this->directory . '/must-not-run';
        try {
            $result = (new NotASandboxLocalEnvironment())->execute(
                'printf first; pwd; printf bad > ' . PosixShell::shellQuote($marker),
                new ExecuteOptions(timeout: 2, cwd: $this->directory . '/absent'),
            );
            self::assertNotSame(0, $result->exitCode);
            self::assertSame('', $result->stdout);
        } catch (SandboxError $error) {
            self::assertNotInstanceOf(SandboxTimeoutError::class, $error);
        }
        self::assertFileDoesNotExist($marker);
    }

    public function testTargetPhpConfigurationCannotConfigureTheSupervisor(): void
    {
        $this->requirePosix();
        $ini = $this->directory . '/target.ini';
        $scan = $this->directory . '/scan';
        $marker = $this->directory . '/prepend-ran';
        $prepend = $this->directory . '/prepend.php';
        $target = $this->directory . '/target.php';
        mkdir($scan);
        file_put_contents($prepend, '<?php file_put_contents(' . var_export($marker, true) . ', "target");');
        $configuration = "disable_functions=posix_setsid\nprecision=7\nauto_prepend_file=\"{$prepend}\"\n";
        file_put_contents($ini, $configuration);
        file_put_contents($scan . '/target.ini', $configuration);
        file_put_contents($target, '<?php echo json_encode([ini_get("precision"), function_exists("posix_setsid"), getenv("PHPRC"), getenv("PHP_INI_SCAN_DIR")], JSON_THROW_ON_ERROR);');
        foreach ([['PHPRC' => $ini], ['PHP_INI_SCAN_DIR' => $scan], ['PHPRC' => $ini, 'PHP_INI_SCAN_DIR' => $scan]] as $extra) {
            $environment = array_replace(getenv(), $extra);
            $events = iterator_to_array((new StreamProcess())->stream('echo', ['environment intact'], new StreamProcessOptions(timeout: 2, env: $environment)));
            $result = end($events);
            self::assertEquals(new ExecutionResult(0, "environment intact\n", ''), $result);
            self::assertFileDoesNotExist($marker, 'The target auto_prepend_file must not run in the supervisor');
        }
        $events = iterator_to_array((new StreamProcess())->stream(PHP_BINARY, [$target], new StreamProcessOptions(timeout: 2, env: array_replace(getenv(), ['PHPRC' => $ini, 'PHP_INI_SCAN_DIR' => $scan]))));
        $result = end($events);
        self::assertInstanceOf(ExecutionResult::class, $result);
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame(['7', false, $ini, $scan], json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('target', file_get_contents($marker));
    }

    public function testMissingShebangInterpreterIsAnExecFailureNotApplicationExit126(): void
    {
        $this->requirePosix();
        $program = $this->directory . '/broken-interpreter';
        file_put_contents($program, "#!/strands-definitely-missing-interpreter\nprintf bad\n");
        chmod($program, 0700);
        try {
            $events = iterator_to_array((new StreamProcess())->stream($program, [], new StreamProcessOptions(timeout: 2, enoentMessage: 'interpreter missing')));
            self::assertEquals(new ExecutionResult(127, '', 'interpreter missing'), array_pop($events));
            foreach ($events as $event) {
                self::assertInstanceOf(StreamChunk::class, $event);
                self::assertStringNotContainsString('Warning: pcntl_exec', $event->data);
            }
        } catch (SandboxError $error) {
            // Without native exec errno, a typed launch error is preferable to
            // inventing ENOENT or claiming the application ran and exited 126.
            self::assertNotInstanceOf(SandboxTimeoutError::class, $error);
            self::assertStringContainsString('Unable to execute', $error->getMessage());
        }
        $this->expectException(SandboxError::class);
        $this->expectExceptionMessage('Unable to execute');
        iterator_to_array((new StreamProcess())->stream($program, [], new StreamProcessOptions(timeout: 2)));
    }

    public function testRealApplicationExit126IsNotAnExecFailure(): void
    {
        $this->requirePosix();
        $events = iterator_to_array((new StreamProcess())->stream('sh', ['-c', 'printf application >&2; exit 126'], new StreamProcessOptions(timeout: 2, enoentMessage: 'must not replace application output')));
        self::assertEquals(new ExecutionResult(126, '', 'application'), end($events));
    }

    public function testLauncherWithoutPcntlSeparatesExecErrorsFromApplication126And127(): void
    {
        $this->requirePosix();
        foreach ([126, 127] as $code) {
            $result = $this->runLauncherWithoutPcntl('/bin/sh', ['-c', 'printf "%s" "$GREETING"; printf application >&2; exit ' . $code]);
            self::assertSame($code, $result['exitCode']);
            self::assertSame('target', $result['stdout']);
            self::assertSame('application', $result['stderr']);
            self::assertNull($result['launchFailure']);
        }
        $program = $this->directory . '/missing-fallback-interpreter';
        file_put_contents($program, "#!/strands-definitely-missing-interpreter\n");
        chmod($program, 0700);
        $result = $this->runLauncherWithoutPcntl($program);
        self::assertSame('exec', $result['launchFailure']['kind'] ?? null);
        self::assertContains($result['launchFailure']['code'] ?? null, [0, 2]);
        self::assertStringContainsString('exec failed', $result['launchFailure']['message'] ?? '');
        self::assertSame('', $result['stdout']);
        self::assertStringNotContainsString('Warning:', $result['stderr']);
    }

    public function testShellListingPreservesEmbeddedNewlinesAndTrailingCarriageReturns(): void
    {
        $this->requirePosix();
        $local = new NotASandboxLocalEnvironment();
        $names = ["line\nbreak", "trailing\r", "both\n\r", ".hidden\nfile", "-leading\noption"];
        foreach ($names as $name) {
            $local->writeFile($this->directory . '/' . $name, 'x');
        }
        $directoryName = "directory\n\r";
        mkdir($this->directory . '/' . $directoryName);
        $names[] = $directoryName;
        sort($names, SORT_STRING);
        $files = (new CurrentSandboxLocalShell($this->directory))->listFiles('.');
        self::assertSame($names, array_map(static fn(FileInfo $file): string => $file->name, $files));
        foreach ($files as $file) {
            self::assertSame($file->name === $directoryName, $file->isDir);
            self::assertNull($file->size);
        }
    }

    public function testOverlongPathsRemainFilesystemErrorsRatherThanMissingPaths(): void
    {
        foreach ([str_repeat('a', 300), 'absent/' . str_repeat('b', 300)] as $name) {
            try {
                (new NotASandboxLocalEnvironment())->listFiles($this->directory . '/' . $name);
                self::fail('Expected a path-length error');
            } catch (SandboxError $error) {
                self::assertNotInstanceOf(SandboxPathNotFoundError::class, $error);
            }
        }
    }

    public function testProcessStreamingIsIncrementalOrderedAndEndsWithExactlyOneResult(): void
    {
        $ackOne = $this->directory . '/ack one';
        $ackTwo = $this->directory . '/ack two';
        $script = 'fwrite(STDOUT, "one"); fflush(STDOUT); while (!is_file($argv[1])) { clearstatcache(); usleep(1000); } '
            . 'fwrite(STDERR, "two"); fflush(STDERR); while (!is_file($argv[2])) { clearstatcache(); usleep(1000); } '
            . 'fwrite(STDOUT, "three"); exit(7);';
        $events = [];
        foreach ((new StreamProcess())->stream(PHP_BINARY, ['-d', 'xdebug.mode=off', '-r', $script, $ackOne, $ackTwo], new StreamProcessOptions(timeout: 3)) as $event) {
            $events[] = $event;
            if ($event instanceof StreamChunk && $event->data === 'one') {
                file_put_contents($ackOne, 'go');
            }
            if ($event instanceof StreamChunk && $event->data === 'two') {
                file_put_contents($ackTwo, 'go');
            }
        }
        self::assertEquals([
            new StreamChunk('one'),
            new StreamChunk('two', StreamType::Stderr),
            new StreamChunk('three'),
            new ExecutionResult(7, 'onethree', 'two'),
        ], $events);
    }

    public function testProcessArgvIsNotInterpretedByAShell(): void
    {
        $args = ['two words', "it's quoted", '$(echo injected)', '`echo injected`', '; exit 5', "line\nbreak", '日本語 🚀', ''];
        $result = $this->runPhp('echo json_encode(array_slice($argv, 1), JSON_THROW_ON_ERROR);', args: $args);
        self::assertSame(0, $result->exitCode);
        self::assertSame($args, json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return iterable<array{int}> */
    public static function exitCodes(): iterable
    {
        foreach ([0, 1, 2, 42, 127, 255] as $code) {
            yield [$code];
        }
    }

    #[DataProvider('exitCodes')]
    public function testProcessExitCodesArePreserved(int $code): void
    {
        self::assertSame($code, $this->runPhp('exit(' . $code . ');')->exitCode);
    }

    public function testProcessMapsSignalExitCode(): void
    {
        $this->requirePosix();
        self::assertSame(137, $this->runPhp('posix_kill(getmypid(), 9);')->exitCode);
    }

    public function testProcessEnvironmentReplacesRatherThanMerges(): void
    {
        $result = $this->runPhp('echo json_encode([getcwd(), getenv("GREETING"), getenv("HOME")], JSON_THROW_ON_ERROR);', new StreamProcessOptions(timeout: 3, cwd: $this->directory, env: ['GREETING' => 'hi']));
        self::assertSame([realpath($this->directory), 'hi', false], json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testProcessPumpsLargeInputAndOutputWithoutDeadlock(): void
    {
        $input = str_repeat('input 日本語 🚀 ', 70_000);
        $prefix = str_repeat('output-', 30_000);
        $result = $this->runPhp('fwrite(STDOUT, str_repeat("output-", 30000)); echo stream_get_contents(STDIN);', new StreamProcessOptions(timeout: 3, input: $input));
        self::assertSame(0, $result->exitCode);
        self::assertSame($prefix . $input, $result->stdout);
        self::assertSame('', $this->runPhp('echo stream_get_contents(STDIN);', new StreamProcessOptions(timeout: 2, input: ''))->stdout);
        self::assertSame(0, $this->runPhp('exit(0);', new StreamProcessOptions(timeout: 2, input: str_repeat('x', 1_000_000)))->exitCode);
    }

    public function testProcessWaitLetsAnIndependentFiberMakeProgress(): void
    {
        $releaseFile = $this->directory . '/release';
        $release = async(static function () use ($releaseFile): void {
            delay(0.01);
            self::assertSame(5, file_put_contents($releaseFile . '.tmp', 'ready'));
            self::assertTrue(rename($releaseFile . '.tmp', $releaseFile));
        });
        $result = $this->runPhp(
            'while (!file_exists($argv[1])) { usleep(1000); } echo file_get_contents($argv[1]);',
            new StreamProcessOptions(timeout: 3),
            [$releaseFile],
        );
        $release->await();

        self::assertSame(0, $result->exitCode);
        self::assertSame('ready', $result->stdout);
    }

    public function testTimeoutCannotBeBlockedByUnreadInputAndKeepsStdinOpenWithoutInput(): void
    {
        foreach ([null, str_repeat('x', 1_000_000)] as $input) {
            $started = microtime(true);
            try {
                $this->runPhp($input === null ? 'stream_get_contents(STDIN);' : 'usleep(5000000);', new StreamProcessOptions(timeout: 0.12, input: $input));
                self::fail('Expected timeout');
            } catch (SandboxTimeoutError $error) {
                self::assertSame(0.12, $error->seconds);
                self::assertLessThan(2, microtime(true) - $started);
            }
        }
    }

    public function testMissingProgramsAreDistinctFromProgramsThatExit127(): void
    {
        $runner = new StreamProcess();
        self::assertEquals([new ExecutionResult(127, '', 'binary not found')], iterator_to_array($runner->stream('strands-current-sandbox-no-program', [], new StreamProcessOptions(enoentMessage: 'binary not found'))));
        $result = $this->runPhp('fwrite(STDERR, "application error"); exit(127);', new StreamProcessOptions(timeout: 2, enoentMessage: 'must not replace application stderr'));
        self::assertSame('application error', $result->stderr);
        $this->expectExceptionMessage('Program not found');
        iterator_to_array($runner->stream('strands-current-sandbox-no-program'));
    }

    public function testRelativeProgramAndCwdAreResolvedWithoutShellOrDoublePrefix(): void
    {
        $this->requirePosix();
        chdir($this->directory);
        mkdir('-working');
        file_put_contents('-working/program', "#!/bin/sh\nprintf 'relative program'\n");
        chmod('-working/program', 0700);
        $events = iterator_to_array((new StreamProcess())->stream('./program', [], new StreamProcessOptions(timeout: 2, cwd: '-working')));
        $result = end($events);
        self::assertEquals(new ExecutionResult(0, 'relative program', ''), $result);
        self::assertSame(0, (new NotASandboxLocalEnvironment())->execute('pwd', new ExecuteOptions(timeout: 2, cwd: '-working'))->exitCode);
        chmod('-working/program', 0600);
        clearstatcache();
        $this->expectExceptionMessage('Program is not executable');
        iterator_to_array((new StreamProcess())->stream('./program', [], new StreamProcessOptions(timeout: 2, cwd: '-working', enoentMessage: 'must not hide permissions')));
    }

    public function testInvalidWorkingDirectoryFailsWithoutSpawning(): void
    {
        $this->expectExceptionMessage('Working directory not found');
        $this->runPhp('echo "should not run";', new StreamProcessOptions(cwd: $this->directory . '/absent'));
    }

    public function testTimeoutIsWallClockAndCarriesAllStreamedPartialOutput(): void
    {
        /** @var \ArrayObject<int, StreamChunk> $chunks */
        $chunks = new \ArrayObject();
        $started = microtime(true);
        $stream = (new StreamProcess())->stream(PHP_BINARY, ['-n', '-r', 'fwrite(STDERR, "warn"); while (true) { fwrite(STDOUT, "x"); usleep(10000); }'], new StreamProcessOptions(timeout: 0.75));
        try {
            foreach ($stream as $event) {
                self::assertInstanceOf(StreamChunk::class, $event);
                $chunks->append($event);
            }
            self::fail('Expected wall-clock timeout');
        } catch (SandboxTimeoutError $error) {
            $stdout = '';
            $stderr = '';
            foreach ($chunks as $chunk) {
                if ($chunk->streamType === StreamType::Stdout) {
                    $stdout .= $chunk->data;
                } else {
                    $stderr .= $chunk->data;
                }
            }
            self::assertSame('Execution timed out after 0.75 seconds', $error->getMessage());
            self::assertNotSame('', $stdout);
            self::assertSame('warn', $stderr);
            self::assertSame($stdout, $error->stdout);
            self::assertSame($stderr, $error->stderr);
            self::assertLessThan(2, microtime(true) - $started);
        }
    }

    public function testTimeoutKillsShellAndItsDescendantHoldingPipes(): void
    {
        $this->requirePosix();
        $local = new NotASandboxLocalEnvironment();
        $started = microtime(true);
        try {
            $local->execute('sleep 30 & child=$!; printf "%s %s\n" "$$" "$child"; wait "$child"', new ExecuteOptions(timeout: 0.5));
            self::fail('Expected timeout');
        } catch (SandboxTimeoutError $error) {
            self::assertLessThan(2, microtime(true) - $started);
            $pids = array_map(intval(...), explode(' ', trim($error->stdout)));
            self::assertCount(2, $pids);
            foreach ($pids as $pid) {
                $this->assertProcessStopped($pid);
            }
        }
    }

    public function testAbandoningOrThrowingIntoAGeneratorKillsAndReapsTheProcess(): void
    {
        $this->requirePosix();
        foreach (['release', 'throw'] as $mode) {
            $stream = (new StreamProcess())->stream(PHP_BINARY, ['-d', 'xdebug.mode=off', '-r', 'echo getmypid(); fflush(STDOUT); usleep(30000000);'], new StreamProcessOptions(timeout: 3));
            $first = $stream->current();
            self::assertInstanceOf(StreamChunk::class, $first);
            $pid = (int) $first->data;
            self::assertGreaterThan(1, $pid);
            if ($mode === 'release') {
                unset($stream);
            } else {
                try {
                    $stream->throw(new \RuntimeException('consumer stopped'));
                    self::fail('Expected consumer exception');
                } catch (\RuntimeException $error) {
                    self::assertSame('consumer stopped', $error->getMessage());
                }
            }
            $this->assertProcessStopped($pid);
        }
    }

    public function testSuccessfulCompletionCleansUpBackgroundChildrenBeforeFinalYield(): void
    {
        $this->requirePosix();
        $stream = (new StreamProcess())->stream('sh', ['-c', 'sleep 30 </dev/null >/dev/null 2>&1 & printf "%s" "$!"'], new StreamProcessOptions(timeout: 2));
        foreach ($stream as $event) {
            if ($event instanceof ExecutionResult) {
                self::assertSame(0, $event->exitCode);
                $this->assertProcessStopped((int) $event->stdout);
                break;
            }
        }
        // Keep the stream alive at its final yield: cleanup must already have happened.
        self::assertTrue($stream->valid());
    }

    public function testCancellationWorksBeforeSpawnAndAfterAChunk(): void
    {
        $token = new CancellationToken();
        $token->cancel();
        try {
            $this->runPhp('file_put_contents($argv[1], "bad");', new StreamProcessOptions(signal: $token), [$this->directory . '/side-effect']);
            self::fail('Expected pre-spawn abort');
        } catch (SandboxAbortError $error) {
            self::assertSame('Execution aborted', $error->getMessage());
            self::assertFileDoesNotExist($this->directory . '/side-effect');
        }
        $this->requirePosix();
        $token = new CancellationToken();
        $pid = 0;
        try {
            foreach ((new StreamProcess())->stream(PHP_BINARY, ['-d', 'xdebug.mode=off', '-r', 'echo getmypid(); fflush(STDOUT); usleep(30000000);'], new StreamProcessOptions(timeout: 3, signal: $token)) as $event) {
                self::assertInstanceOf(StreamChunk::class, $event);
                $pid = (int) $event->data;
                $token->cancel();
            }
            self::fail('Expected in-flight abort');
        } catch (SandboxAbortError) {
            $this->assertProcessStopped($pid);
        }
    }

    public function testUtf8SurvivesSplitPipeWritesAndMalformedTailIsReplaced(): void
    {
        $result = $this->runPhp('fwrite(STDOUT, "caf\xc3"); fflush(STDOUT); usleep(20000); fwrite(STDOUT, "\xa9\xe2\x98\x95"); fwrite(STDERR, "\xf0\x9f");');
        self::assertSame('café☕', $result->stdout);
        self::assertSame("\u{FFFD}", $result->stderr);
        $value = 'café☕日本語🚀';
        for ($split = 0; $split <= strlen($value); $split++) {
            $decoder = new Utf8Decoder();
            $first = $decoder->decode(substr($value, 0, $split));
            $second = $decoder->decode(substr($value, $split), final: true);
            self::assertSame(1, preg_match('//u', $first));
            self::assertSame($value, $first . $second);
        }
        self::assertSame("\u{FFFD}A\u{FFFD}", (new Utf8Decoder())->decode("\xffA\xe2\x82", final: true));
    }

    public function testWindowsCommandBuilderEncodesUtf16AndDoesNotStopOnStderr(): void
    {
        $args = WindowsShell::args('Write-Output "€🚀"');
        self::assertSame(['-NoProfile', '-NonInteractive', '-EncodedCommand'], array_slice($args, 0, 3));
        $bytes = base64_decode($args[3], true);
        self::assertNotFalse($bytes);
        self::assertStringContainsString("\xac\x20\x3d\xd8\x80\xde", $bytes);
        $ascii = str_replace("\0", '', $bytes);
        self::assertStringContainsString('[Console]::OutputEncoding = [System.Text.Encoding]::UTF8', $ascii);
        self::assertStringContainsString('$ok = $?', $ascii);
        self::assertStringContainsString('exit $LASTEXITCODE', $ascii);
        self::assertStringNotContainsString('$ErrorActionPreference', $ascii);
        self::assertSame(['OTHER' => 'same', 'PATH' => 'new', 'probe' => 'override'], WindowsShell::hostEnvWith(['Path' => 'old', 'OTHER' => 'same', 'Probe' => 'host'], ['PATH' => 'new', 'probe' => 'override']));
    }

    public function testWindowsPowerShellRuntimeSemantics(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Requires Windows PowerShell');
        }
        $local = new NotASandboxLocalEnvironment();
        self::assertSame(3, $local->execute('cmd /c "exit 3"', new ExecuteOptions(timeout: 3))->exitCode);
        $warning = $local->execute('cmd /c "echo warn 1>&2"', new ExecuteOptions(timeout: 3));
        self::assertSame(0, $warning->exitCode);
        self::assertStringContainsString('warn', $warning->stderr);
        self::assertSame(1, $local->execute('Get-Item C:\\strands-current-sandbox-missing', new ExecuteOptions(timeout: 3))->exitCode);
        self::assertSame(0, $local->execute('Get-Item C:\\strands-current-sandbox-missing; Write-Output after', new ExecuteOptions(timeout: 3))->exitCode);
        self::assertSame(str_repeat('x', 8000), trim($local->execute("Write-Output '" . str_repeat('x', 8000) . "'", new ExecuteOptions(timeout: 3))->stdout));
    }

    /**
     * Exercise the internal wire protocol with an isolated PHP startup lacking pcntl.
     * @param list<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string, launchFailure: array{kind: string, code: int, message: string}|null}
     */
    private function runLauncherWithoutPcntl(string $program, array $args = []): array
    {
        /** @var list<string> $command */
        $command = (new \ReflectionMethod(StreamProcess::class, 'posixCommand'))->invoke(null, $program, $args);
        array_splice($command, 2, 0, ['-d', 'disable_functions=pcntl_exec']);
        $files = [];
        $process = null;
        $pid = null;
        try {
            foreach ([1, 2, 3, 4] as $descriptor) {
                $file = tmpfile();
                self::assertIsResource($file);
                $files[$descriptor] = $file;
            }
            fwrite($files[4], serialize(['GREETING' => 'target']));
            rewind($files[4]);
            $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], ...$files], $pipes, env_vars: []);
            self::assertIsResource($process);
            $status = proc_get_status($process);
            $pid = $status['pid'];
            $deadline = microtime(true) + 2;
            while ($status['running']) {
                self::assertLessThan($deadline, microtime(true), 'Fallback launcher did not complete');
                usleep(1_000);
                $status = proc_get_status($process);
            }
            /** @var array{kind: string, code: int, message: string}|null $failure */
            $failure = (new \ReflectionMethod(StreamProcess::class, 'readLaunchFailure'))->invoke(null, $files[3]);
            $output = [];
            foreach ([1, 2] as $descriptor) {
                rewind($files[$descriptor]);
                $data = stream_get_contents($files[$descriptor]);
                self::assertIsString($data);
                $output[$descriptor] = $data;
            }

            return [
                'exitCode' => $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'],
                'stdout' => $output[1],
                'stderr' => $output[2],
                'launchFailure' => $failure,
            ];
        } finally {
            if (is_resource($process)) {
                if ($pid !== null && $pid > 1) {
                    @posix_kill(-$pid, 9);
                }
                @proc_terminate($process, 9);
            }
            foreach ($files as $file) {
                fclose($file);
            }
            if (is_resource($process)) {
                proc_close($process);
            }
        }
    }

    /** @param list<string> $args */
    private function runPhp(string $script, ?StreamProcessOptions $options = null, array $args = []): ExecutionResult
    {
        $stdout = '';
        $stderr = '';
        $result = null;
        foreach ((new StreamProcess())->stream(PHP_BINARY, ['-d', 'xdebug.mode=off', '-r', $script, ...$args], $options ?? new StreamProcessOptions(timeout: 3)) as $event) {
            self::assertNull($result, 'No output may follow the final result');
            if ($event instanceof ExecutionResult) {
                $result = $event;
            } elseif ($event->streamType === StreamType::Stdout) {
                self::assertSame(1, preg_match('//u', $event->data));
                $stdout .= $event->data;
            } else {
                self::assertSame(1, preg_match('//u', $event->data));
                $stderr .= $event->data;
            }
        }
        self::assertInstanceOf(ExecutionResult::class, $result);
        self::assertSame($stdout, $result->stdout);
        self::assertSame($stderr, $result->stderr);

        return $result;
    }

    private function requirePosix(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_kill')) {
            self::markTestSkipped('Requires a POSIX host with ext-posix');
        }
    }

    private function assertProcessStopped(int $pid): void
    {
        self::assertGreaterThan(1, $pid);
        for ($attempt = 0; $attempt < 30; $attempt++) {
            if (!@posix_kill($pid, 0)) {
                return;
            }
            usleep(5_000);
        }
        // A killed descendant can briefly remain a zombie until the host's reaper
        // collects it. It cannot run or keep pipes open and is not a live process leak.
        $events = iterator_to_array((new StreamProcess())->stream('ps', ['-o', 'stat=', '-p', (string) $pid], new StreamProcessOptions(timeout: 1)));
        $last = end($events);
        self::assertInstanceOf(ExecutionResult::class, $last);
        self::assertTrue(trim($last->stdout) === '' || str_starts_with(trim($last->stdout), 'Z'), "Process {$pid} survived cleanup: {$last->stdout}");
    }

    private function removeDirectory(string $directory): void
    {
        chmod($directory, 0700);
        foreach (new \FilesystemIterator($directory) as $entry) {
            self::assertInstanceOf(\SplFileInfo::class, $entry);
            if ($entry->isDir() && !$entry->isLink()) {
                $this->removeDirectory($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}
