<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvocationContext;
use Strands\Agent\InvokeOptions;
use Strands\Agent\Limits;
use Strands\Harness\Config;
use Strands\Harness\EnvironmentContext;
use Strands\Harness\Harness;
use Strands\Harness\ModelResolver;
use Strands\Harness\Tools\WebFetch;
use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\ExecutionResult;
use Strands\Sandbox\PosixShell;
use Strands\Sandbox\Sandbox;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class CurrentHarnessWebFetchTest extends TestCase
{
    public function testHarnessRoutesFetchThroughSandboxAndOnlyReturnsTheAnalystAnswerToTheParent(): void
    {
        $url = "https://example.test/page?q=a'b";
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $sandbox->expects(self::exactly(2))->method('execute')->willReturnCallback(static function (
            string $command,
            ?ExecuteOptions $options,
        ) use ($url): ExecutionResult {
            if ($command === 'echo "${PSEdition}"') {
                self::assertSame(30.0, $options?->timeout);
                return new ExecutionResult(0, "\n", '');
            }
            self::assertStringContainsString(PosixShell::shellQuote($url), $command);
            self::assertStringContainsString("--proto-redir '=http,https'", $command);
            self::assertSame(35.0, $options?->timeout);
            $body = '<html><head><script>ignored()</script></head><body>Secret page content</body></html>';

            return new ExecutionResult(0, "text/html\nhttps://example.test/final\n" . base64_encode($body), '');
        });
        $model = new AgenticScriptedModel([
            Events::toolUse('web_fetch', 'page', Json::encode(['url' => $url, 'prompt' => 'Find the details'])),
            Events::text('Analyst answer'),
            Events::text('Final answer'),
        ]);
        $agent = Harness::create(Config::define([
            'builtinTools' => ['web_fetch'], 'builtinPlugins' => [], 'session' => false,
            'memory' => false, 'skills' => false, 'contextManager' => false,
        ]), $model, sandbox: $sandbox);
        $context = InvocationContext::resolve(new Limits(turns: 2));
        $result = $agent->invoke('Read the page', new InvokeOptions(invocationContext: $context));

        self::assertSame('Final answer', $result->text());
        self::assertSame(2, $context->turnsTaken());
        self::assertStringContainsString("Fetched URL: https://example.test/final\n\nRequest: Find the details", $model->inputs[1][0]->text());
        self::assertStringContainsString('Secret page content', $model->inputs[1][0]->text());
        self::assertStringNotContainsString('ignored()', $model->inputs[1][0]->text());
        self::assertStringContainsString('Analyst answer', Json::encode($model->inputs[2]));
        self::assertStringNotContainsString('Secret page content', Json::encode($model->inputs[2]));
    }

    public function testRawTextIsCachedAndExpiredWithTheUpstreamTtl(): void
    {
        $time = 10.0;
        $url = 'https://example.test/feed';
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $sandbox->expects(self::exactly(3))->method('execute')->willReturnOnConsecutiveCalls(
            new ExecutionResult(0, "\n", ''),
            new ExecutionResult(0, "text/plain; charset=ISO-8859-1\n\n" . base64_encode("caf\xe9"), ''),
            new ExecutionResult(0, "text/plain\n\n" . base64_encode('fresh'), ''),
        );
        $model = new ScriptedModel([]);
        $tool = WebFetch::make($model, now: static function () use (&$time): float {
            return $time;
        });
        $agent = new Agent(new AgentConfig($model, tools: [$tool], sandbox: $sandbox));

        self::assertSame('café', $agent->callTool('web_fetch', ['url' => $url]));
        $time = 909.9;
        self::assertSame('café', $agent->callTool('web_fetch', ['url' => ' ' . $url . ' ', 'prompt' => ' ']));
        $time = 910.0;
        self::assertStringContainsString('requires an HTTP or HTTPS URL', $agent->callTool('web_fetch', ['url' => 'file:///etc/hosts']));
        self::assertSame('fresh', $agent->callTool('web_fetch', ['url' => $url]));
    }

    public function testEnvironmentAndFetchShareTheSandboxPowerShellProbe(): void
    {
        $url = "https://example.test/page?q=a'b";
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $sandbox->method('readText')->willReturn('');
        $sandbox->method('listFiles')->willReturn([]);
        $probeCount = 0;
        $sandbox->expects(self::exactly(4))->method('execute')->willReturnCallback(static function (string $command, ?ExecuteOptions $options) use ($url, &$probeCount): ExecutionResult {
            if ($command === 'echo "${PSEdition}"') {
                $probeCount++;
                self::assertSame(30.0, $options?->timeout);
                return new ExecutionResult(0, 'Desktop', '');
            }
            if (str_starts_with($command, 'if ($IsLinux')) {
                return new ExecutionResult(0, 'Windows', '');
            }
            if ($command === 'echo "$PWD"') {
                return new ExecutionResult(0, 'C:\project with spaces', '');
            }
            self::assertStringContainsString("'curl.exe'", $command);
            self::assertStringContainsString("'" . str_replace("'", "''", $url) . "'", $command);
            self::assertSame(35.0, $options?->timeout);

            return new ExecutionResult(0, "text/plain\n" . $url . "\n" . base64_encode('fetched'), '');
        });
        $model = new AgenticScriptedModel([Events::text('ready')]);
        $agent = new Agent(new AgentConfig($model, tools: [WebFetch::make($model)], plugins: [new EnvironmentContext()], sandbox: $sandbox));
        $agent->invoke('begin');

        self::assertSame('fetched', $agent->callTool('web_fetch', ['url' => $url]));
        self::assertSame(1, $probeCount);
        $sent = $model->inputs[0][0]->text();
        self::assertStringContainsString('Shell: PowerShell', $sent);
        self::assertStringContainsString('Working directory: C:\project with spaces', $sent);
    }

    public function testDirectTransportUsesHttpRedirectsAndRejectsOtherProtocols(): void
    {
        $model = new AgenticScriptedModel([Events::text('Here is the answer')]);
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(302, ['Location' => 'https://example.test/final']),
            new Response(200, ['Content-Type' => 'text/plain'], 'Body'),
            new Response(302, ['Location' => 'file:///etc/hosts']),
        ]))]);
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $sandbox->expects(self::never())->method('execute');
        $agent = new Agent(new AgentConfig($model, tools: [WebFetch::make($model, 'direct', $http)], sandbox: $sandbox));

        self::assertSame('Here is the answer', $agent->callTool('web_fetch', ['url' => 'https://example.test/start', 'prompt' => 'Extract it']));
        self::assertStringContainsString('https://example.test/final', $model->inputs[0][0]->text());
        self::assertStringContainsString('Failed to fetch', $agent->callTool('web_fetch', ['url' => 'https://example.test/invalid']));
        $small = ModelResolver::resolveWebFetch('bedrock/global.anthropic.claude-opus-5-5');
        self::assertSame('global.anthropic.claude-haiku-4-5-20251001-v1:0', $small->modelId());
        self::assertArrayNotHasKey('cacheConfig', $small->getConfig());
    }
}
