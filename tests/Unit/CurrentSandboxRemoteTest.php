<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\CancellationToken;
use Strands\Sandbox\DockerSandbox;
use Strands\Sandbox\DockerSandboxOptions;
use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\ExecutionResult;
use Strands\Sandbox\FileInfo;
use Strands\Sandbox\OutputFile;
use Strands\Sandbox\PosixShell;
use Strands\Sandbox\PosixShellSandbox;
use Strands\Sandbox\ProcessRunner;
use Strands\Sandbox\Sandbox;
use Strands\Sandbox\SandboxAbortError;
use Strands\Sandbox\SandboxError;
use Strands\Sandbox\SandboxIsADirectoryError;
use Strands\Sandbox\SandboxPathNotFoundError;
use Strands\Sandbox\SandboxPermissionError;
use Strands\Sandbox\SandboxTimeoutError;
use Strands\Sandbox\SshSandbox;
use Strands\Sandbox\SshSandboxOptions;
use Strands\Sandbox\StreamChunk;
use Strands\Sandbox\StreamProcess;
use Strands\Sandbox\StreamProcessOptions;
use Strands\Sandbox\StreamType;
use Strands\Tests\Fixtures\CurrentSandboxRemoteLocalRunner;
use Strands\Tests\Fixtures\CurrentSandboxRemoteRunner;
use Strands\Tests\Fixtures\ScriptedModel;

final class CurrentSandboxRemoteTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/strands-current-remote-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->directory, 0700));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    /** @return iterable<string, array{string}> */
    public static function backends(): iterable
    {
        yield 'docker' => ['docker'];
        yield 'ssh' => ['ssh'];
    }

    public function testDockerDefaultsAttachWithoutCreatingOrRemovingContainers(): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $options = new DockerSandboxOptions(container: 'my-container');
        $sandbox = new DockerSandbox($options, $runner);
        self::assertSame('my-container', $sandbox->container);
        self::assertNull($sandbox->workingDir);
        self::assertNull($options->user);
        self::assertSame([], $runner->calls, 'Construction must not launch or take ownership of a container');
        self::assertInstanceOf(Sandbox::class, $sandbox);
        self::assertInstanceOf(PosixShellSandbox::class, $sandbox);
        $sandbox->execute('echo hi');
        $call = $this->call($runner);
        self::assertSame('docker', $call['program']);
        self::assertSame(['exec', '--', 'my-container', 'sh', '-c', 'echo hi'], $call['args']);
        self::assertEquals(new StreamProcessOptions(enoentMessage: 'docker is not installed or not on PATH'), $call['options']);
        $sandbox->execute('again');
        unset($sandbox);
        self::assertCount(2, $runner->calls);
        self::assertSame(['exec', 'exec'], array_map(static fn(array $record): string => $record['args'][0], $runner->calls));
        self::assertSame([0, 1], $runner->closed);
    }

    public function testDockerFlagsKeepUserCwdAndEnvironmentValuesLiteral(): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $sandbox = new DockerSandbox(new DockerSandboxOptions('container', workingDir: '/app', user: '1000:1001'), $runner);
        $value = "it's \$(literal) `literal`; first=second\n日本語 🚀";
        $command = 'printf "%s" "$FOO"; printf warn >&2; exit 3';
        $sandbox->execute($command, new ExecuteOptions(cwd: "/override with ' quotes", env: ['FOO' => $value, 'BAR' => 'second']));
        self::assertSame([
            'exec', '--user', '1000:1001', '-w', "/override with ' quotes",
            '-e', 'FOO=' . $value, '-e', 'BAR=second', '--', 'container', 'sh', '-c', $command,
        ], $this->call($runner)['args']);
        self::assertNull($this->call($runner)['options']->cwd, 'Remote cwd must not change the local CLI cwd');
        self::assertNull($this->call($runner)['options']->env, 'Container env must not replace the local CLI env');
        self::assertNull($this->call($runner)['options']->input, 'Heredoc file/code transport does not need Docker stdin');
        $sandbox->execute('pwd');
        self::assertSame(['exec', '--user', '1000:1001', '-w', '/app', '--', 'container', 'sh', '-c', 'pwd'], $this->call($runner, 1)['args']);
        self::assertSame('/app', $sandbox->workingDir);
    }

    public function testDockerNullAndEmptyOptionsAreNotConfused(): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $sandbox = new DockerSandbox(new DockerSandboxOptions('container', workingDir: '/app', user: ''), $runner);
        $sandbox->execute('pwd', new ExecuteOptions(cwd: '', env: []));
        self::assertSame(['exec', '--user', '', '-w', '', '--', 'container', 'sh', '-c', 'pwd'], $this->call($runner)['args']);
    }

    public function testDockerDestinationCannotBecomeAFlagOrLocalShellCommand(): void
    {
        foreach (['--privileged', '-u', 'name; touch local-file', "name with ' quotes"] as $container) {
            $runner = new CurrentSandboxRemoteRunner();
            (new DockerSandbox(new DockerSandboxOptions($container), $runner))->execute('echo hi');
            self::assertSame(['exec', '--', $container, 'sh', '-c', 'echo hi'], $this->call($runner)['args']);
        }
    }

    public function testSshDefaultsAndStatelessCwdOverrides(): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $options = new SshSandboxOptions(host: 'user@host', workingDir: '/workspace');
        $sandbox = new SshSandbox($options, $runner);
        self::assertSame('user@host', $sandbox->host);
        self::assertSame('/workspace', $sandbox->workingDir);
        self::assertSame(22, $options->port);
        self::assertFalse($options->allowUnknownHosts);
        self::assertFalse($options->allowUnsafeSshOptions);
        self::assertSame([], $runner->calls);
        $sandbox->execute('echo hi');
        self::assertSame([
            '-o', 'StrictHostKeyChecking=accept-new', '-o', 'BatchMode=yes', '-p', '22',
            '-o', 'LogLevel=ERROR', '--', 'user@host', "cd '/workspace' || exit; echo hi",
        ], $this->call($runner)['args']);
        self::assertEquals(new StreamProcessOptions(enoentMessage: 'ssh is not installed or not on PATH'), $this->call($runner)['options']);
        $sandbox->execute('pwd', new ExecuteOptions(cwd: '/override'));
        self::assertSame("cd '/override' || exit; pwd", $this->command($runner, 1));
        $sandbox->execute('pwd');
        self::assertSame("cd '/workspace' || exit; pwd", $this->command($runner, 2));
        self::assertSame('/workspace', $sandbox->workingDir);
        unset($sandbox);
        self::assertCount(3, $runner->calls, 'SSH has no persistent session or shutdown command');
        self::assertSame([0, 1, 2], $runner->closed);
    }

    public function testSshIdentityPortOptionsAndHostKeyPolicyHaveExactCliOrder(): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $sandbox = new SshSandbox(new SshSandboxOptions(
            host: 'host-alias',
            workingDir: '/remote',
            identityFile: "/keys/it's a key; literal",
            port: 2222,
            sshOptions: ['ConnectTimeout=5', 'ServerAliveInterval=30', 'Compression yes', 'LogLevel=VERBOSE'],
            allowUnknownHosts: true,
        ), $runner);
        $sandbox->execute('ls');
        self::assertSame([
            '-o', 'StrictHostKeyChecking=no', '-o', 'BatchMode=yes', '-p', '2222',
            '-i', "/keys/it's a key; literal",
            '-o', 'ConnectTimeout=5', '-o', 'ServerAliveInterval=30', '-o', 'Compression yes',
            '-o', 'LogLevel=VERBOSE', '-o', 'LogLevel=ERROR', '--', 'host-alias', "cd '/remote' || exit; ls",
        ], $this->call($runner)['args']);
        self::assertNull($this->call($runner)['options']->cwd);
        self::assertNull($this->call($runner)['options']->env);
    }

    public function testSshEmptyIdentityIsOmittedAndDashPrefixedIdentityRemainsAnArgument(): void
    {
        foreach ([null, '', '-oProxyCommand=not-a-flag'] as $identity) {
            $runner = new CurrentSandboxRemoteRunner();
            (new SshSandbox(new SshSandboxOptions('h', '/w', identityFile: $identity), $runner))->execute('pwd');
            $expected = ['-o', 'StrictHostKeyChecking=accept-new', '-o', 'BatchMode=yes', '-p', '22'];
            if ($identity !== null && $identity !== '') {
                array_push($expected, '-i', $identity);
            }
            array_push($expected, '-o', 'LogLevel=ERROR', '--', 'h', "cd '/w' || exit; pwd");
            self::assertSame($expected, $this->call($runner)['args']);
        }
    }

    public function testSshRemoteEnvironmentAndWorkingDirectoryAreShellQuotedNotLocallyEvaluated(): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $cwd = "/remote path/it's \$(literal)";
        $value = "it's \$(literal) `literal`; value=more\n日本語 🚀";
        $sandbox = new SshSandbox(new SshSandboxOptions('h', $cwd), $runner);
        $sandbox->execute('printf "%s" "$FOO" | cat', new ExecuteOptions(env: ['FOO' => $value, 'BAR' => 'second']));
        self::assertSame(
            'cd ' . PosixShell::shellQuote($cwd) . ' || exit; export FOO=' . PosixShell::shellQuote($value)
                . " BAR='second' && " . 'printf "%s" "$FOO" | cat',
            $this->command($runner),
        );
        (new SshSandbox(new SshSandboxOptions('h', '-directory'), $runner))->execute('pwd');
        self::assertSame("cd './-directory' || exit; pwd", $this->command($runner, 1));
    }

    /** @return iterable<string, array{string}> */
    public static function allowedSshOptions(): iterable
    {
        $names = [
            'addressfamily', 'bindaddress', 'bindinterface', 'canonicaldomains',
            'canonicalizefallbacklocal', 'canonicalizehostname', 'canonicalizemaxdots',
            'canonicalizepermittedcnames', 'checkhostip', 'ciphers', 'compression',
            'connectionattempts', 'connecttimeout', 'hostkeyalgorithms', 'hostname',
            'identitiesonly', 'ipqos', 'kbdinteractiveauthentication', 'kexalgorithms',
            'loglevel', 'macs', 'numberofpasswordprompts', 'passwordauthentication',
            'port', 'preferredauthentications', 'pubkeyacceptedalgorithms',
            'pubkeyauthentication', 'rekeylimit', 'serveralivecountmax',
            'serveraliveinterval', 'tcpkeepalive', 'updatehostkeys', 'user', 'verifyhostkeydns',
        ];
        foreach ($names as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('allowedSshOptions')]
    public function testEveryUpstreamAllowedOptionIsCaseInsensitiveAndPassedVerbatim(string $name): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $option = strtoupper($name) . '=literal';
        (new SshSandbox(new SshSandboxOptions('h', '/w', sshOptions: [$option]), $runner))->execute('command');
        self::assertSame(['-o', $option, '-o', 'LogLevel=ERROR', '--', 'h', "cd '/w' || exit; command"], array_slice($this->call($runner)['args'], -7));
    }

    public function testAllowlistIsExactlyThePinnedUpstreamSet(): void
    {
        $constant = (new \ReflectionClass(SshSandboxOptions::class))->getReflectionConstant('ALLOWED_SSH_OPTIONS');
        self::assertInstanceOf(\ReflectionClassConstant::class, $constant);
        $expected = array_keys(iterator_to_array(self::allowedSshOptions()));
        self::assertCount(34, $expected);
        self::assertSame($expected, $constant->getValue());
        foreach (['ConnectTimeout 10', "ConnectTimeout\t10", 'ConnectTimeout=10=literal'] as $option) {
            self::assertSame([$option], (new SshSandboxOptions('h', '/w', sshOptions: [$option]))->sshOptions);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenSshOptions(): iterable
    {
        $options = [
            'ProxyCommand=anything', 'proxycommand=anything', 'PROXYCOMMAND=anything',
            'ProxyJump=bastion', 'Include=/tmp/config', 'Match exec "anything"',
            'LocalCommand=anything', 'PermitLocalCommand=yes',
            'LocalForward=8080:localhost:80', 'RemoteForward=9090:localhost:80', 'DynamicForward=1080',
            'RemoteCommand=anything', 'ControlMaster=auto', 'ControlPath=/tmp/socket', 'ControlPersist=yes',
            'IdentityFile=/keys/key', 'IdentityAgent=/tmp/agent', 'CertificateFile=/tmp/cert',
            'PKCS11Provider=/tmp/library', 'SecurityKeyProvider=/tmp/library', 'KnownHostsCommand=anything',
            'UserKnownHostsFile=/tmp/hosts', 'GlobalKnownHostsFile=/tmp/hosts',
            'StrictHostKeyChecking=no', 'BatchMode=no', 'SendEnv=*', 'SetEnv=A=B',
            'Host=*', 'UnknownOption=value', '', ' ConnectTimeout=5', "\tConnectTimeout=5",
        ];
        foreach ($options as $index => $option) {
            yield (string) $index => [$option];
        }
    }

    #[DataProvider('forbiddenSshOptions')]
    public function testUnapprovedOptionsAreRejectedAtConstruction(string $option): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        try {
            $sandbox = new SshSandbox(new SshSandboxOptions('h', '/w', sshOptions: [$option]), $runner);
            self::fail('Expected the AppSec allowlist to reject the option for ' . $sandbox->host);
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('not allowed', $error->getMessage());
            self::assertStringContainsString('allowUnsafeSshOptions', $error->getMessage());
            self::assertSame([], $runner->calls);
        }
    }

    public function testUnsafeOptionsRequireExplicitOptInAndStillUseSingleArgvEntries(): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $unsafe = ['ProxyCommand=echo "explicitly trusted"; true', 'Include=/trusted/config', 'Match exec "trusted"'];
        (new SshSandbox(new SshSandboxOptions('h', '/w', sshOptions: $unsafe, allowUnsafeSshOptions: true), $runner))->execute('cmd');
        self::assertSame([
            '-o', 'StrictHostKeyChecking=accept-new', '-o', 'BatchMode=yes', '-p', '22',
            '-o', $unsafe[0], '-o', $unsafe[1], '-o', $unsafe[2], '-o', 'LogLevel=ERROR', '--', 'h', "cd '/w' || exit; cmd",
        ], $this->call($runner)['args']);
    }

    public function testConfigurationCopiesOptionStringsAndCannotBeMutatedAfterValidation(): void
    {
        $value = 'ConnectTimeout=5';
        $input = [&$value];
        $options = new SshSandboxOptions('h', '/w', sshOptions: $input);
        $value = 'ProxyCommand=must-not-appear';
        $input[] = 'Include=must-not-appear';
        self::assertSame(['ConnectTimeout=5'], $options->sshOptions);
        foreach ([SshSandboxOptions::class, DockerSandboxOptions::class] as $type) {
            self::assertTrue((new \ReflectionClass($type))->isReadOnly());
        }
        $runner = new CurrentSandboxRemoteRunner();
        (new SshSandbox($options, $runner))->execute('cmd');
        self::assertSame(['-o', 'ConnectTimeout=5', '-o', 'LogLevel=ERROR', '--', 'h', "cd '/w' || exit; cmd"], array_slice($this->call($runner)['args'], -7));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function invalidConfigurations(): iterable
    {
        yield 'empty container' => ['docker', ['container' => '']];
        yield 'NUL container' => ['docker', ['container' => "bad\0container"]];
        yield 'NUL Docker cwd' => ['docker', ['workingDir' => "bad\0cwd"]];
        yield 'NUL Docker user' => ['docker', ['user' => "bad\0user"]];
        foreach (['', ' ', '-oProxyCommand=anything', '--', '-F/trusted/config', "\t-oAnything", "h\nhost", "h\rhost", "h\0host"] as $index => $host) {
            yield 'invalid host ' . $index => ['ssh', ['host' => $host]];
        }
        yield 'NUL SSH cwd' => ['ssh', ['workingDir' => "bad\0cwd"]];
        yield 'NUL identity' => ['ssh', ['identityFile' => "bad\0key"]];
        foreach ([-1, 0, 65536, PHP_INT_MAX] as $port) {
            yield 'invalid port ' . $port => ['ssh', ['port' => $port]];
        }
        yield 'associative options' => ['ssh', ['sshOptions' => ['name' => 'ConnectTimeout=5']]];
        yield 'numeric option' => ['ssh', ['sshOptions' => [42]]];
        yield 'null option' => ['ssh', ['sshOptions' => [null]]];
        yield 'nested option' => ['ssh', ['sshOptions' => [['ConnectTimeout=5']]]];
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationFailsBeforeAnyCliLaunch(string $backend, array $arguments): void
    {
        $type = $backend === 'docker' ? DockerSandboxOptions::class : SshSandboxOptions::class;
        $defaults = $backend === 'docker' ? ['container' => 'container'] : ['host' => 'h', 'workingDir' => '/w'];
        $this->expectException(\InvalidArgumentException::class);
        (new \ReflectionClass($type))->newInstanceArgs(array_replace($defaults, $arguments));
    }

    public function testControlCharactersCannotInjectSshConfigurationRecordsEvenWithUnsafeOptIn(): void
    {
        foreach ([false, true] as $unsafe) {
            foreach (["ConnectTimeout=5\nProxyCommand=bad", "ConnectTimeout=5\rProxyCommand=bad", "ConnectTimeout=5\0ProxyCommand=bad"] as $option) {
                try {
                    new SshSandboxOptions('h', '/w', sshOptions: [$option], allowUnsafeSshOptions: $unsafe);
                    self::fail('Expected single-line, NUL-free SSH configuration');
                } catch (\InvalidArgumentException $error) {
                    self::assertNotSame('', $error->getMessage());
                }
            }
        }
    }

    public function testSshDestinationsArePositionalForAliasesIpv4Ipv6AndUriForms(): void
    {
        foreach (['user@host', 'host-alias', '192.0.2.10', '2001:db8::123', 'user@[::1]', 'ssh://user@host:2222'] as $host) {
            $runner = new CurrentSandboxRemoteRunner();
            (new SshSandbox(new SshSandboxOptions($host, '/w'), $runner))->execute('cmd');
            self::assertSame(['--', $host, "cd '/w' || exit; cmd"], array_slice($this->call($runner)['args'], -3));
        }
        foreach ([1, 65535] as $port) {
            self::assertSame($port, (new SshSandboxOptions('h', '/w', port: $port))->port);
        }
    }

    #[DataProvider('backends')]
    public function testDefaultRunnerIsTheRealProcessImplementation(string $backend): void
    {
        $sandbox = $backend === 'docker'
            ? new DockerSandbox(new DockerSandboxOptions('container'))
            : new SshSandbox(new SshSandboxOptions('h', '/w'));
        $property = new \ReflectionProperty($sandbox, 'runner');
        self::assertInstanceOf(StreamProcess::class, $property->getValue($sandbox));
        self::assertInstanceOf(Sandbox::class, $sandbox);
    }

    #[DataProvider('backends')]
    public function testStreamOrderFinalResultExitCodesAndArtifactsAreUnchanged(string $backend): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $sandbox = $this->sandbox($backend, $runner);
        foreach ([0, 3, 125, 126, 127, 255] as $code) {
            $events = [
                new StreamChunk('one'),
                new StreamChunk('warning', StreamType::Stderr),
                new StreamChunk('two'),
                new ExecutionResult($code, 'onetwo', 'warning', [new OutputFile('artifact', "\0\xff")]),
            ];
            $runner->enqueue($events);
            self::assertSame($events, iterator_to_array($sandbox->executeStreaming('command')));
        }
        self::assertSame(range(0, 5), $runner->closed);
    }

    #[DataProvider('backends')]
    public function testTimeoutCancellationAndSpawnErrorsAreNotWrappedOrSwallowed(string $backend): void
    {
        foreach ([new SandboxTimeoutError(0.05, 'out', 'err'), new SandboxAbortError(), new SandboxError('spawn failed')] as $expected) {
            $runner = new CurrentSandboxRemoteRunner();
            $chunks = [new StreamChunk('out'), new StreamChunk('err', StreamType::Stderr)];
            $runner->enqueue($chunks, $expected);
            $signal = new CancellationToken();
            $caught = null;
            $events = [];
            try {
                foreach ($this->sandbox($backend, $runner)->executeStreaming('cmd', new ExecuteOptions(timeout: 0.05, signal: $signal)) as $event) {
                    $events[] = $event;
                }
            } catch (SandboxError $error) {
                $caught = $error;
            }
            self::assertSame($expected, $caught);
            self::assertSame($chunks, $events);
            self::assertSame(0.05, $this->call($runner)['options']->timeout);
            self::assertSame($signal, $this->call($runner)['options']->signal);
            self::assertSame([0], $runner->closed);
        }
    }

    #[DataProvider('backends')]
    public function testAbandonedStreamsDelegateCleanupWithoutExtraRemoteCommands(string $backend): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $chunk = new StreamChunk('started');
        $runner->enqueue([$chunk, new ExecutionResult(0, 'started', '')]);
        $stream = $this->sandbox($backend, $runner)->executeStreaming('cmd');
        self::assertSame([], $runner->calls, 'Execution must be lazy');
        self::assertSame($chunk, $stream->current());
        self::assertSame([], $runner->closed);
        unset($stream);
        self::assertSame([0], $runner->closed);
        self::assertCount(1, $runner->calls, 'Do not invent docker rm/stop or SSH shutdown invocations');
    }

    #[DataProvider('backends')]
    public function testMissingExecutableOptionsAndNonzeroClientResultsArePreserved(string $backend): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $result = new ExecutionResult(127, '', $backend . ' is not installed or not on PATH');
        $runner->enqueue([$result]);
        self::assertSame($result, $this->sandbox($backend, $runner)->execute('command'));
        self::assertSame($result->stderr, $this->call($runner)['options']->enoentMessage);
    }

    #[DataProvider('backends')]
    public function testEnvironmentAndCommandValidationHappensBeforeRunnerInvocation(string $backend): void
    {
        foreach ([['BAD-KEY' => 'value'], ["GOOD\n" => 'value'], ['GOOD' => "bad\0value"]] as $environment) {
            $runner = new CurrentSandboxRemoteRunner();
            try {
                $this->sandbox($backend, $runner)->execute('cmd', new ExecuteOptions(env: $environment));
                self::fail('Expected invalid environment rejection');
            } catch (\InvalidArgumentException) {
                self::assertSame([], $runner->calls);
            }
        }
        foreach (['command', 'cwd'] as $field) {
            $runner = new CurrentSandboxRemoteRunner();
            try {
                $this->sandbox($backend, $runner)->execute($field === 'command' ? "bad\0command" : 'cmd', new ExecuteOptions(cwd: $field === 'cwd' ? "bad\0cwd" : null));
                self::fail('Expected NUL rejection');
            } catch (\InvalidArgumentException) {
                self::assertSame([], $runner->calls);
            }
        }
    }

    #[DataProvider('backends')]
    public function testInheritedCodeExecutionTransportsLiteralSourceAndForwardsOptions(string $backend): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $result = new ExecutionResult(7, 'code', 'warn');
        $runner->enqueue([$result]);
        $source = "literal ' \" \$(not-expanded) `not-expanded`\n日本語 🚀\0";
        $token = new CancellationToken();
        $options = new ExecuteOptions(timeout: 0.2, cwd: '/override', env: ['CODE_ENV' => 'literal'], signal: $token);
        self::assertSame($result, $this->sandbox($backend, $runner)->executeCode($source, 'fake-lang.99', $options));
        $command = $this->command($runner);
        self::assertStringContainsString(base64_encode($source), $command);
        self::assertStringContainsString('base64 -d << ', $command);
        self::assertStringContainsString('| fake-lang.99', $command);
        self::assertSame(2, preg_match_all('/STRANDS_EOF_[0-9a-f]{16}/', $command));
        self::assertSame(0.2, $this->call($runner)['options']->timeout);
        self::assertSame($token, $this->call($runner)['options']->signal);
        foreach (['../bin/sh', 'sh -c', "sh\n", 'sh;cmd'] as $language) {
            try {
                $this->sandbox($backend, $runner)->executeCode('x', $language);
                self::fail('Expected language validation');
            } catch (\InvalidArgumentException) {
                self::assertCount(1, $runner->calls);
            }
        }
    }

    #[DataProvider('backends')]
    public function testInheritedFilesystemProtocolUsesRemoteCommandsAndBinaryFraming(string $backend): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $sandbox = $this->sandbox($backend, $runner);
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        $runner->enqueue([new ExecutionResult(0, chunk_split(base64_encode($bytes), 40, "\n"), '')]);
        self::assertSame($bytes, $sandbox->readFile("it's a file"));
        self::assertStringContainsString('base64 < ' . PosixShell::quotePath("it's a file"), $this->command($runner));
        $sandbox->writeFile("nested/it's a file", $bytes);
        self::assertStringContainsString(base64_encode($bytes), $this->command($runner, 1));
        self::assertStringContainsString('mkdir -p', $this->command($runner, 1));
        $runner->enqueue([new ExecutionResult(0, "f\t" . base64_encode("line\n\r") . "\nd\t" . base64_encode('dir') . "\n", '')]);
        self::assertEquals([new FileInfo('dir', true), new FileInfo("line\n\r", false)], $sandbox->listFiles('.'));
        self::assertStringContainsString('base64 | tr', $this->command($runner, 2));
        $sandbox->removeFile('-leading-file');
        self::assertStringContainsString("rm './-leading-file'", $this->command($runner, 3));
        self::assertCount(4, $runner->calls);
        foreach ($runner->calls as $record) {
            self::assertSame($backend, $record['program']);
        }
    }

    #[DataProvider('backends')]
    public function testFilesystemErrorsAndMissingFinalResultsPreserveTheSandboxContract(string $backend): void
    {
        $runner = new CurrentSandboxRemoteRunner();
        $sandbox = $this->sandbox($backend, $runner);
        $runner->enqueue([new ExecutionResult(77, '', 'missing')]);
        try {
            $sandbox->listFiles('missing');
            self::fail('Expected missing directory');
        } catch (SandboxPathNotFoundError $error) {
            self::assertSame('missing', $error->path);
        }
        $runner->enqueue([new ExecutionResult(255, '', 'transport or permission failure')]);
        try {
            $sandbox->listFiles('.');
            self::fail('Expected transport failure');
        } catch (SandboxError $error) {
            self::assertNotInstanceOf(SandboxPathNotFoundError::class, $error);
            self::assertSame('transport or permission failure', $error->getMessage());
        }
        $runner->enqueue([new ExecutionResult(1, '', 'read failed')]);
        try {
            $sandbox->readFile('file');
            self::fail('Expected remote read error');
        } catch (SandboxError $error) {
            self::assertSame('read failed', $error->getMessage());
        }
        foreach ([77 => SandboxPathNotFoundError::class, 78 => SandboxIsADirectoryError::class, 79 => SandboxPermissionError::class] as $status => $expected) {
            $runner->enqueue([new ExecutionResult($status, '', 'translated error')]);
            try {
                $sandbox->readFile('named path');
                self::fail('Expected an identified read error.');
            } catch (SandboxError $error) {
                self::assertInstanceOf($expected, $error);
                self::assertSame('named path', $error->path);
            }
        }
        $runner->enqueue([]);
        $this->expectExceptionMessage('executeStreaming() did not yield an ExecutionResult');
        $sandbox->execute('cmd');
    }

    #[DataProvider('backends')]
    public function testRealLocalShellEmulationExercisesRemoteFileAndCodeProtocolsWithoutServers(string $backend): void
    {
        $this->requirePosix();
        $cwd = $this->directory . "/it's a work dir; \$(literal)";
        mkdir($cwd);
        $runner = new CurrentSandboxRemoteLocalRunner($this->directory);
        $sandbox = $this->sandbox($backend, $runner, $cwd);
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        $path = "nested/it's a file; \$(literal).bin";
        $sandbox->writeFile($path, $bytes);
        self::assertSame($bytes, $sandbox->readFile($path));
        $newlineParent = "parent\n/child.bin";
        $sandbox->writeFile($newlineParent, $bytes);
        self::assertSame($bytes, $sandbox->readFile($newlineParent));
        try {
            $sandbox->readFile("parent\n/missing.bin");
            self::fail('Expected a missing file error.');
        } catch (SandboxPathNotFoundError $error) {
            self::assertSame("parent\n/missing.bin", $error->path);
        }
        try {
            $sandbox->readFile("parent\n");
            self::fail('Expected a directory error.');
        } catch (SandboxIsADirectoryError $error) {
            self::assertSame("parent\n", $error->path);
        }
        $sandbox->writeText("line\n\r", '日本語 🚀');
        self::assertSame('日本語 🚀', $sandbox->readText("line\n\r"));
        $files = $sandbox->listFiles('.');
        self::assertContainsEquals(new FileInfo("line\n\r", false), $files);
        self::assertContainsEquals(new FileInfo('nested', true), $files);
        self::assertContainsEquals(new FileInfo("parent\n", true), $files);
        self::assertNotContainsEquals(new FileInfo('parent', true), $files, 'The protocol must not trim newlines and create the wrong parent');
        $value = "it's \$(literal) `literal`; 日本語 🚀\n";
        $before = getenv('STRANDS_CURRENT_REMOTE_ENV');
        $result = $sandbox->executeCode('printf "%s" "$STRANDS_CURRENT_REMOTE_ENV"', 'sh', new ExecuteOptions(timeout: 2, env: ['STRANDS_CURRENT_REMOTE_ENV' => $value]));
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame($value, $result->stdout);
        self::assertSame($before, getenv('STRANDS_CURRENT_REMOTE_ENV'));
        $sandbox->removeFile($path);
        self::assertFileDoesNotExist($cwd . '/' . $path);
        foreach ($runner->calls as $call) {
            self::assertSame($backend, $call['program'], 'Only the injected fixture executes these commands locally');
        }
    }

    #[DataProvider('backends')]
    public function testMissingRemoteCwdCannotRunLaterStatementsInTheDefaultDirectory(string $backend): void
    {
        $this->requirePosix();
        $runner = new CurrentSandboxRemoteLocalRunner($this->directory);
        $sandbox = $this->sandbox($backend, $runner, $this->directory . '/absent');
        try {
            $result = $sandbox->execute('printf first; pwd; printf bad > should-not-exist', new ExecuteOptions(timeout: 2));
            self::assertNotSame(0, $result->exitCode);
            self::assertSame('', $result->stdout);
        } catch (SandboxError $error) {
            self::assertNotInstanceOf(SandboxTimeoutError::class, $error);
        }
        self::assertFileDoesNotExist($this->directory . '/should-not-exist');
    }

    #[DataProvider('backends')]
    public function testRemoteAgentRegistersShellAndSandboxFileEditor(string $backend): void
    {
        $this->requirePosix();
        $runner = new CurrentSandboxRemoteLocalRunner($this->directory);
        $sandbox = $this->sandbox($backend, $runner, $this->directory);
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), sandbox: $sandbox));
        self::assertContains('sandbox_file_editor', $agent->toolNames());
        self::assertContains('sandbox_shell', $agent->toolNames());
        $initialCalls = count($runner->calls);

        $path = $this->directory . '/nested/notes';
        $call = static fn (string $command, array $input = []): mixed =>
            $agent->callTool('sandbox_file_editor', ['command' => $command, 'path' => $path] + $input);
        self::assertSame('File created successfully at ' . $path . '.', $call('create', ['file_text' => "\talpha\nsame\nsame\n"]));
        $view = $call('view', ['view_range' => [1, 1]]);
        self::assertIsString($view);
        self::assertStringContainsString("     1          alpha\n", $view);
        self::assertSame("\talpha\nsame\nsame\n", file_get_contents($path));
        self::assertSame('error', $agent->callToolResult('sandbox_file_editor', [
            'command' => 'str_replace', 'path' => $path, 'old_str' => 'same', 'new_str' => 'lost',
        ])->status);
        self::assertSame("\talpha\nsame\nsame\n", file_get_contents($path));
        $call('str_replace', ['old_str' => "\talpha", 'new_str' => "\tβ"]);
        $call('insert', ['insert_line' => 1, 'new_str' => "\tinserted"]);
        self::assertSame("\tβ\n\tinserted\nsame\nsame\n", file_get_contents($path));
        self::assertSame('error', $agent->callToolResult('sandbox_file_editor', [
            'command' => 'create', 'path' => $path, 'file_text' => 'would overwrite',
        ])->status);
        file_put_contents($this->directory . '/nested/.hidden', 'hidden');
        mkdir($this->directory . '/nested/subdir');
        file_put_contents($this->directory . '/nested/subdir/child', 'child file');
        $listing = $agent->callTool('sandbox_file_editor', ['command' => 'view', 'path' => $this->directory . '/nested']);
        self::assertIsString($listing);
        self::assertStringContainsString("notes\n", $listing);
        self::assertStringContainsString("subdir/child\n", $listing);
        self::assertStringNotContainsString('.hidden', $listing);
        self::assertSame(['output' => 'remote-shell', 'error' => '', 'exit_code' => 0], $agent->callTool('sandbox_shell', ['command' => 'printf remote-shell']));
        foreach ($runner->calls as $entry) {
            self::assertSame($backend, $entry['program']);
        }
        self::assertSame(0, $initialCalls);
    }

    private function sandbox(string $backend, ProcessRunner $runner, string $workingDir = '/work'): Sandbox
    {
        return $backend === 'docker'
            ? new DockerSandbox(new DockerSandboxOptions('container', workingDir: $workingDir), $runner)
            : new SshSandbox(new SshSandboxOptions('h', $workingDir), $runner);
    }

    /** @return array{program: string, args: list<string>, options: StreamProcessOptions} */
    private function call(CurrentSandboxRemoteRunner $runner, int $index = 0): array
    {
        self::assertArrayHasKey($index, $runner->calls);
        $call = $runner->calls[$index];
        self::assertInstanceOf(StreamProcessOptions::class, $call['options']);

        return ['program' => $call['program'], 'args' => $call['args'], 'options' => $call['options']];
    }

    private function command(CurrentSandboxRemoteRunner $runner, int $index = 0): string
    {
        $call = $this->call($runner, $index);

        return $call['args'][count($call['args']) - 1];
    }

    private function requirePosix(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_kill')) {
            self::markTestSkipped('Local transport emulation requires POSIX; no Docker or SSH server is used');
        }
    }

    private function removeDirectory(string $directory): void
    {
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
