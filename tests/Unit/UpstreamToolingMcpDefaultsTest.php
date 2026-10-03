<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpConfigLoader;
use Strands\Mcp\McpToolProvider;
use Strands\Mcp\TransportMcpClient;
use Strands\Tests\Fixtures\RecordingMcpTransport;

final class UpstreamToolingMcpDefaultsTest extends TestCase
{
    public function testBulkDefaultsSanitizeNamesAndRespectServerOverrides(): void
    {
        $servers = McpConfigLoader::resolve([
            'awslabs.docs' => ['command' => 'unused'],
            'explicit' => ['command' => 'unused', 'toolNamePrefix' => 'chosen_'],
            'bare' => ['command' => 'unused', 'toolNamePrefix' => ''],
            'invalid' => ['transport' => 'unknown'],
        ], continueOnError: true, prefixWithServerName: true);

        self::assertSame(['awslabs.docs', 'explicit', 'bare'], array_keys($servers));
        self::assertSame('awslabs_docs_lookup', $servers['awslabs.docs']->clientConfig->localToolName('lookup'));
        self::assertSame('chosen_lookup', $servers['explicit']->clientConfig->localToolName('lookup'));
        self::assertSame('lookup', $servers['bare']->clientConfig->localToolName('lookup'));
        self::assertTrue($servers['awslabs.docs']->clientConfig->continueOnError);
    }

    public function testPerServerContinueOnErrorOverridesMethodDefault(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        McpConfigLoader::resolve([
            'invalid' => ['transport' => 'unknown', 'continueOnError' => false],
        ], continueOnError: true);
    }

    public function testProviderCanIsolateFailureToLoadTools(): void
    {
        $config = new McpClientConfig(continueOnError: true);
        $provider = new McpToolProvider(new TransportMcpClient(new RecordingMcpTransport([])), $config);

        self::assertSame([], $provider->tools());
    }

    public function testProviderPropagatesFailureWithoutContinueOnError(): void
    {
        $provider = new McpToolProvider(new TransportMcpClient(new RecordingMcpTransport([])));

        $this->expectException(\RuntimeException::class);
        $provider->tools();
    }
}
