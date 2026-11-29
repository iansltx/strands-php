<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\CancellationSignal;
use Strands\Agent\StateStore;
use Strands\Exceptions\ToolValidationError;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\ExecutionResult;
use Strands\Sandbox\Sandbox;
use Strands\Sandbox\SandboxAbortError;
use Strands\Sandbox\SandboxTimeoutError;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\ToolContext;
use Strands\VendedTools\PythonRepl;
use Strands\VendedTools\PythonReplError;
use Strands\VendedTools\SandboxToolTimeoutError;
use Strands\VendedTools\Shell;
use Strands\VendedTools\ShellExecutionError;

final class CurrentSandboxVendedToolsTest extends TestCase
{
    /** @return iterable<string, array{bool}> */
    public static function tools(): iterable
    {
        yield 'shell' => [false];
        yield 'python' => [true];
    }

    #[DataProvider('tools')]
    public function testMetadataAndSchema(bool $python): void
    {
        $tool = $python ? PythonRepl::make() : Shell::make();
        $field = $python ? 'code' : 'command';
        self::assertSame($python ? 'python_repl' : 'shell', $tool->name());
        self::assertSame($python ? PythonRepl::DESCRIPTION : Shell::DESCRIPTION, $tool->description());
        self::assertSame([
            'type' => 'object',
            'properties' => [
                $field => [
                    'type' => 'string',
                    'description' => $python ? 'Python source to execute.' : 'The shell command to execute.',
                ],
                'timeout' => [
                    'type' => 'integer',
                    'default' => 120,
                    'description' => 'Timeout in seconds (default: 120).' . ($python ? ' Must be positive.' : ''),
                ],
            ],
            'required' => [$field],
        ], $tool->spec()->inputSchema);
        $custom = $python
            ? PythonRepl::make(name: 'custom_python', description: '')
            : Shell::make(name: 'custom_shell', description: 'custom');
        self::assertSame($python ? 'custom_python' : 'custom_shell', $custom->name());
        self::assertSame($python ? '' : 'custom', $custom->description());
    }

    #[DataProvider('tools')]
    public function testDefaultToolUsesOnlyTheSuppliedAgentSandbox(bool $python): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $sandbox->expects(self::never())->method($python ? 'execute' : 'executeCode');
        foreach (['readFile', 'writeFile', 'readText', 'writeText', 'removeFile', 'listFiles'] as $method) {
            $sandbox->expects(self::never())->method($method);
        }
        $signal = $this->createStub(CancellationSignal::class);
        $options = self::callback(static fn (ExecuteOptions $options): bool =>
            $options->timeout === 120.0 && $options->signal === $signal
            && $options->cwd === null && $options->env === null);
        $expectation = $sandbox->expects(self::once())->method($python ? 'executeCode' : 'execute');
        if ($python) {
            $expectation->with('remote-only-code', 'python3', $options);
        } else {
            $expectation->with('remote-only-command', $options);
        }
        $expectation->willReturn(new ExecutionResult(42, "out\n", "err\n"));
        $tool = $python ? PythonRepl::make() : Shell::make();
        $agent = self::agent($sandbox, [$tool]);
        self::assertSame($tool, $agent->toolRegistry()->get($tool->name()));
        $result = self::invokeTool(
            $tool,
            [$python ? 'code' : 'command' => $python ? 'remote-only-code' : 'remote-only-command'],
            $agent,
            $signal
        );
        self::assertSame(['output' => "out\n", 'error' => "err\n", 'exit_code' => 42], self::payload($result));
    }

    public function testShellUsesTheConfiguredDefaultTimeoutAndKeepsExplicitOverrides(): void
    {
        $timeouts = [];
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects(self::exactly(2))->method('execute')->willReturnCallback(static function (string $command, ExecuteOptions $options) use (&$timeouts): ExecutionResult {
            $timeouts[] = $options->timeout;

            return new ExecutionResult(0, $command, '');
        });
        $tool = Shell::make($sandbox, defaultTimeout: 37);
        $agent = self::agent(tools: [$tool]);
        self::assertSame(37, $tool->spec()->inputSchema['properties']['timeout']['default']);
        self::assertSame('default', self::payload(self::invokeTool($tool, ['command' => 'default'], $agent))['output']);
        self::assertSame('explicit', self::payload(self::invokeTool($tool, ['command' => 'explicit', 'timeout' => 8], $agent))['output']);
        self::assertSame([37.0, 8.0], $timeouts);

        $this->expectException(\InvalidArgumentException::class);
        Shell::make(defaultTimeout: 0);
    }

    #[DataProvider('tools')]
    public function testBindingOverridesAgentAndForwardsTimeoutAndLanguage(bool $python): void
    {
        $bound = $this->createMock(Sandbox::class);
        $other = $this->createMock(Sandbox::class);
        $other->method('getTools')->willReturn([]);
        $other->expects(self::never())->method('execute');
        $other->expects(self::never())->method('executeCode');
        $options = self::callback(static fn (ExecuteOptions $options): bool => $options->timeout === 7.0);
        $expectation = $bound->expects(self::once())->method($python ? 'executeCode' : 'execute');
        if ($python) {
            $expectation->with('pass', 'python3.12', $options);
        } else {
            $expectation->with('remote-command', $options);
        }
        $expectation->willReturn(new ExecutionResult(0, 'bound', ''));
        $tool = $python ? PythonRepl::make($bound, language: 'python3.12') : Shell::make($bound);
        $result = self::invokeTool(
            $tool,
            [$python ? 'code' : 'command' => $python ? 'pass' : 'remote-command', 'timeout' => 7],
            self::agent($other)
        );
        self::assertSame(['output' => 'bound', 'error' => '', 'exit_code' => 0], self::payload($result));
    }

    #[DataProvider('tools')]
    public function testInvalidInputIsRejectedBeforeExecution(bool $python): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects(self::never())->method('execute');
        $sandbox->expects(self::never())->method('executeCode');
        $tool = $python ? PythonRepl::make($sandbox) : Shell::make($sandbox);
        $field = $python ? 'code' : 'command';
        foreach (
            [[], [$field => 123], [$field => null], [$field => []], [$field => 'x', 'timeout' => '1'],
            [$field => 'x', 'timeout' => true], [$field => 'x', 'timeout' => null],
            [$field => 'x', 'timeout' => 0.5]] as $input
        ) {
            $result = self::invokeTool($tool, $input);
            self::assertSame('error', $result->status);
            self::assertInstanceOf(ToolValidationError::class, $result->error);
        }
        if ($python) {
            foreach ([0, -1] as $timeout) {
                $result = self::invokeTool($tool, ['code' => 'pass', 'timeout' => $timeout]);
                self::assertInstanceOf(\InvalidArgumentException::class, $result->error);
                self::assertStringContainsString('timeout must be a positive', $result->error->getMessage());
            }
        }
    }

    public function testPythonFactoryRejectsInterpreterInjectionAndEmptyName(): void
    {
        foreach (['', 'python3; touch /tmp/unsafe', 'py thon', "python3\n", '/usr/bin/python3', 'python3|sh'] as $language) {
            try {
                PythonRepl::make(language: $language);
                self::fail('Invalid language accepted');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('language', $error->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('name must be a non-empty string');
        PythonRepl::make(name: '');
    }

    #[DataProvider('tools')]
    public function testSandboxFailuresAreTypedAndCancellationIsNotWrapped(bool $python): void
    {
        foreach ([new \RuntimeException('remote unavailable'), new SandboxAbortError()] as $cause) {
            $sandbox = $this->createMock(Sandbox::class);
            $sandbox->expects(self::once())->method($python ? 'executeCode' : 'execute')->willThrowException($cause);
            $tool = $python ? PythonRepl::make($sandbox) : Shell::make($sandbox);
            $result = self::invokeTool($tool, [$python ? 'code' : 'command' => 'x']);
            self::assertSame('error', $result->status);
            if ($cause instanceof SandboxAbortError) {
                self::assertSame($cause, $result->error);
            } else {
                self::assertInstanceOf($python ? PythonReplError::class : ShellExecutionError::class, $result->error);
                self::assertSame($cause, $result->error->getPrevious());
                self::assertSame('remote unavailable', $result->error->getMessage());
            }
        }
    }

    #[DataProvider('tools')]
    public function testTimeoutConversionRetainsPartialOutputAndOriginalTypedCause(bool $python): void
    {
        $cause = new SandboxTimeoutError(1, "partial\n", "warning\n");
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects(self::once())->method($python ? 'executeCode' : 'execute')->willThrowException($cause);
        $tool = $python ? PythonRepl::make($sandbox) : Shell::make($sandbox);
        $result = self::invokeTool($tool, [$python ? 'code' : 'command' => 'x']);
        self::assertSame('error', $result->status);
        self::assertInstanceOf(SandboxToolTimeoutError::class, $result->error);
        self::assertSame($cause, $result->error->getPrevious());
        self::assertSame(1.0, $result->error->seconds);
        self::assertSame("partial\n", $result->error->stdout);
        self::assertSame("warning\n", $result->error->stderr);
        self::assertInstanceOf(TextBlock::class, $result->content[0]);
        self::assertSame('Error: ' . $result->error->getMessage(), $result->content[0]->text);
        self::assertSame(
            ['output' => "partial\n", 'error' => "warning\n", 'exit_code' => 124],
            json_decode(explode("\n", $result->content[0]->text, 2)[1], true, flags: JSON_THROW_ON_ERROR)
        );
        self::assertSame(
            $result->error->partial,
            json_decode(explode("\n", $result->error->getMessage(), 2)[1], true, flags: JSON_THROW_ON_ERROR)
        );
    }

    public function testDefaultAgentLocalShellCapturesBothStreamsExitAndFreshState(): void
    {
        self::requirePosix();
        $agent = self::agent(tools: [Shell::make()]);
        self::assertSame(['output' => "hello\n", 'error' => "oops\n", 'exit_code' => 42], self::payload(
            $agent->callToolResult('shell', ['command' => 'printf "hello\n"; printf "oops\n" >&2; exit 42']),
        ));
        self::payload($agent->callToolResult('shell', ['command' => 'export STRANDS_VENDED_TEST=fresh; cd /']));
        self::assertSame("empty\n", self::payload($agent->callToolResult('shell', [
            'command' => 'printenv STRANDS_VENDED_TEST || printf "empty\n"',
        ]))['output']);
        self::assertSame(getcwd() . "\n", self::payload($agent->callToolResult('shell', ['command' => 'pwd']))['output']);
    }

    public function testDefaultAgentPythonHasFreshMemoryPersistentFilesAndNoStdin(): void
    {
        $agent = self::pythonAgent();
        self::assertSame(['output' => "45\n", 'error' => '', 'exit_code' => 0], self::payload(
            $agent->callToolResult('python_repl', ['code' => 'print(sum(range(10)))']),
        ));
        foreach (['raise ValueError("bad")' => 'ValueError: bad', 'input()' => 'EOFError'] as $code => $error) {
            $payload = self::payload($agent->callToolResult('python_repl', ['code' => $code]));
            self::assertNotSame(0, $payload['exit_code']);
            self::assertStringContainsString($error, $payload['error']);
        }
        $path = tempnam(sys_get_temp_dir(), 'strands-vended-');
        self::assertNotFalse($path);
        try {
            $quoted = json_encode($path, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $written = self::payload($agent->callToolResult('python_repl', [
                'code' => "x = 42\nwith open({$quoted}, 'w') as f: f.write(str(x))",
            ]));
            self::assertSame(['output' => '', 'error' => '', 'exit_code' => 0], $written);
            $missing = self::payload($agent->callToolResult('python_repl', ['code' => 'print(x)']));
            self::assertNotSame(0, $missing['exit_code']);
            self::assertStringContainsString('NameError', $missing['error']);
            self::assertSame("42\n", self::payload($agent->callToolResult('python_repl', [
                'code' => "with open({$quoted}) as f: print(f.read())",
            ]))['output']);
        } finally {
            unlink($path);
        }
    }

    #[DataProvider('tools')]
    public function testActualProcessTimeoutContainsBothPartialStreams(bool $python): void
    {
        self::requirePosix();
        $agent = $python ? self::pythonAgent() : self::agent(tools: [Shell::make()]);
        $result = $agent->callToolResult($python ? 'python_repl' : 'shell', [
            $python ? 'code' : 'command' => $python
                ? "import sys, time\nprint('partial', flush=True)\nprint('warn', file=sys.stderr, flush=True)\ntime.sleep(10)"
                : 'printf "partial\n"; printf "warn\n" >&2; sleep 10',
            'timeout' => 1,
        ]);
        self::assertSame('error', $result->status);
        self::assertInstanceOf(SandboxToolTimeoutError::class, $result->error);
        self::assertSame(['output' => "partial\n", 'error' => "warn\n", 'exit_code' => 124], $result->error->partial);
    }

    #[DataProvider('tools')]
    public function testCancellationStopsTheActualLocalProcess(bool $python): void
    {
        self::requirePosix();
        $agent = $python ? self::pythonAgent() : self::agent();
        $signal = new class implements CancellationSignal {
            private readonly float $deadline;

            public function __construct()
            {
                $this->deadline = microtime(true) + 0.2;
            }

            public function isCancelled(): bool
            {
                return microtime(true) >= $this->deadline;
            }
        };
        $started = microtime(true);
        $result = self::invokeTool(
            $python ? PythonRepl::make() : Shell::make(),
            [$python ? 'code' : 'command' => $python ? 'import time; time.sleep(10)' : 'sleep 10'],
            $agent,
            $signal,
        );
        self::assertSame('error', $result->status);
        self::assertInstanceOf(SandboxAbortError::class, $result->error);
        self::assertLessThan(5, microtime(true) - $started);
    }

    /** @param list<FunctionTool> $tools */
    private static function agent(?Sandbox $sandbox = null, array $tools = []): Agent
    {
        return new Agent(new AgentConfig(new ScriptedModel([]), sandbox: $sandbox, tools: $tools));
    }

    /** @param array<string, mixed> $input */
    private static function invokeTool(
        FunctionTool $tool,
        array $input,
        ?Agent $agent = null,
        ?CancellationSignal $signal = null,
    ): ToolResultBlock {
        $stream = $tool->stream(new ToolContext(
            new ToolUseBlock($tool->name(), 'test-id', $input),
            $agent ?? self::agent(),
            new StateStore(),
            $signal,
        ));
        iterator_to_array($stream);
        return $stream->getReturn();
    }

    /** @return array{output: string, error: string, exit_code: int} */
    private static function payload(ToolResultBlock $result): array
    {
        self::assertSame('success', $result->status);
        self::assertNull($result->error);
        self::assertCount(1, $result->content);
        self::assertInstanceOf(JsonBlock::class, $result->content[0]);
        $payload = $result->content[0]->json;
        self::assertIsArray($payload);
        self::assertSame(['output', 'error', 'exit_code'], array_keys($payload));
        self::assertIsString($payload['output']);
        self::assertIsString($payload['error']);
        self::assertIsInt($payload['exit_code']);
        return $payload;
    }

    private static function requirePosix(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX shell required for local integration tests.');
        }
    }

    private static function pythonAgent(): Agent
    {
        self::requirePosix();
        $agent = self::agent(tools: [Shell::make(), PythonRepl::make()]);
        $probe = self::payload($agent->callToolResult('shell', ['command' => 'command -v python3']));
        if ($probe['exit_code'] !== 0) {
            self::markTestSkipped('python3 is not available in the default local environment.');
        }
        return $agent;
    }
}
