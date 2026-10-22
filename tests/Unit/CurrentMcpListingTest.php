<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpToolProvider;
use Strands\Mcp\McpToolsChangedHandler;
use Strands\Mcp\TransportMcpClient;
use Strands\Tests\Fixtures\NotifyingMcpTransport;
use Strands\Tests\Fixtures\RecordingMcpTransport;

final class CurrentMcpListingTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, array<string, mixed>}> */
    public static function lists(): iterable
    {
        yield 'tools' => ['listTools', 'tools/list', 'tools', ['name' => 'lookup']];
        yield 'prompts' => ['listPrompts', 'prompts/list', 'prompts', ['name' => 'review']];
        yield 'resources' => ['listResources', 'resources/list', 'resources', ['name' => 'doc', 'uri' => 'file:///doc']];
        yield 'templates' => [
            'listResourceTemplates', 'resources/templates/list', 'resourceTemplates',
            ['name' => 'docs', 'uriTemplate' => 'file:///{name}'],
        ];
    }

    /** @param array<string, mixed> $item */
    #[DataProvider('lists')]
    public function testNoTokenAggregatesPages(string $api, string $method, string $key, array $item): void
    {
        $transport = new RecordingMcpTransport([
            $method => [[$key => [$item], 'nextCursor' => 'second'], [$key => [$item]]],
        ]);
        $client = new TransportMcpClient($transport);
        $result = $client->$api();

        self::assertCount(2, $result);
        self::assertSame([[], ['cursor' => 'second']], array_column($transport->requests, 'params'));
        if (!is_array($result)) {
            self::assertNull($result->paginationToken());
        }
    }

    /** @param array<string, mixed> $item */
    #[DataProvider('lists')]
    public function testExplicitTokenReturnsOnePage(string $api, string $method, string $key, array $item): void
    {
        $transport = new RecordingMcpTransport([$method => [$key => [$item], 'nextCursor' => 'next']]);
        $client = new TransportMcpClient($transport, new McpClientConfig(listMaxPages: 1));
        $result = $api === 'listTools' ? $client->listToolsPage('chosen') : $client->$api('chosen');

        self::assertCount(1, $result);
        self::assertSame('next', $result->paginationToken());
        self::assertSame([['cursor' => 'chosen']], array_column($transport->requests, 'params'));
    }

    /** @param array<string, mixed> $item */
    #[DataProvider('lists')]
    public function testDefaultCapBoundsEvenRepeatedCursor(string $api, string $method, string $key, array $item): void
    {
        $transport = new RecordingMcpTransport([$method => [$key => [$item], 'nextCursor' => 'again']]);
        $client = new TransportMcpClient($transport);
        try {
            $client->$api();
            self::fail('Expected page cap.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('page cap (64)', $exception->getMessage());
            self::assertCount(64, $transport->requests);
        }
    }

    /** @param array<string, mixed> $item */
    #[DataProvider('lists')]
    public function testConfiguredCapAndOptOut(string $api, string $method, string $key, array $item): void
    {
        $transport = new RecordingMcpTransport([$method => [$key => [$item], 'nextCursor' => 'next']]);
        $client = new TransportMcpClient($transport, new McpClientConfig(listMaxPages: 2));
        try {
            $client->$api();
            self::fail('Expected configured cap.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('page cap (2)', $exception->getMessage());
            self::assertCount(2, $transport->requests);
        }

        $transport = new RecordingMcpTransport([
            $method => [[$key => [$item], 'nextCursor' => 'second'], [$key => []]],
        ]);
        self::assertCount(1, (new TransportMcpClient($transport, new McpClientConfig(listMaxPages: 0)))->$api());
    }

    public function testNegativeCapIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new McpClientConfig(listMaxPages: -1);
    }

    public function testListChangedBurstRefreshesOnceAndDoesNotRecurse(): void
    {
        $transport = new NotifyingMcpTransport([
            'tools/call' => ['content' => []],
            'tools/list' => ['tools' => [['name' => 'new_tool']]],
        ]);
        $handler = $this->createMock(McpToolsChangedHandler::class);
        $handler->expects(self::once())->method('handle')->with([], self::callback(
            static fn (array $tools): bool => count($tools) === 1 && $tools[0]->name === 'new_tool',
        ));
        $transport->queueNotification('notifications/tools/list_changed');
        $transport->queueNotification('notifications/tools/list_changed');
        $transport->withOnRequest(static function (string $method) use ($transport): void {
            if ($method === 'tools/list') {
                $transport->queueNotification('notifications/tools/list_changed');
            }
        });
        $client = new TransportMcpClient($transport, new McpClientConfig(onToolsChanged: $handler));

        $client->callTool('lookup', []);

        self::assertSame(['tools/call', 'tools/list'], array_column($transport->requests, 'method'));
        self::assertSame('new_tool', $client->cachedTools()[0]->name);
    }

    public function testOverlongPrefixedToolIsSkippedWithWarningOnlyWhenLenient(): void
    {
        $transport = new RecordingMcpTransport(['tools/list' => ['tools' => [
            ['name' => str_repeat('x', 63)],
            ['name' => 'valid'],
        ]]]);
        $config = new McpClientConfig(toolNamePrefix: 'p_', continueOnError: true);
        $log = tempnam(sys_get_temp_dir(), 'mcp-warning-');
        self::assertNotFalse($log);
        $previous = ini_set('error_log', $log);
        try {
            $tools = (new McpToolProvider(new TransportMcpClient($transport), $config))->tools();
            self::assertSame(['p_valid'], array_map(static fn ($tool): string => $tool->name(), $tools));
            $warning = file_get_contents($log);
            self::assertNotFalse($warning);
            self::assertStringContainsString('64 character limit', $warning);
            self::assertStringContainsString('Skipping tool', $warning);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            unlink($log);
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('shorter prefix');
        (new McpToolProvider(new TransportMcpClient($transport), new McpClientConfig(toolNamePrefix: 'p_')))->tools();
    }

    public function testExactly64CharacterPrefixedNameIsKept(): void
    {
        $transport = new RecordingMcpTransport(['tools/list' => ['tools' => [['name' => str_repeat('x', 62)]]]]);
        $tools = (new McpToolProvider(
            new TransportMcpClient($transport),
            new McpClientConfig(toolNamePrefix: 'p_'),
        ))->tools();
        self::assertSame(64, strlen($tools[0]->name()));
    }
}
