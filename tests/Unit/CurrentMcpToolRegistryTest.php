<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpTransport;
use Strands\Mcp\TransportMcpClient;
use Strands\Tests\Fixtures\NotifyingMcpTransport;
use Strands\Tests\Fixtures\RecordingMcpTransport;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolRegistry;

use function Amp\async;

final class CurrentMcpToolRegistryTest extends TestCase
{
    public function testAgentInstallsClientsAndRefreshesOnlyTheirOwnTools(): void
    {
        $transport = new NotifyingMcpTransport([
            'tools/list' => [
                self::tools('old', 'replaced'),
                self::tools('new', 'local', 'other', 'retrieve_context', 'invalid name'),
            ],
            'tools/call' => ['content' => [['type' => 'text', 'text' => 'remote response']]],
        ]);
        $first = new TransportMcpClient($transport);
        $second = new TransportMcpClient(new RecordingMcpTransport(['tools/list' => self::tools('other')]));
        $local = self::local('local');
        $agent = new Agent(new AgentConfig(new ScriptedModel([]), tools: [$first, $second, $local], contextManager: 'auto'));
        $registry = $agent->toolRegistry();
        $log = tempnam(sys_get_temp_dir(), 'strands-mcp-registry-');
        self::assertNotFalse($log);
        $previousLog = ini_set('error_log', $log);
        try {
            self::assertSame(['local', 'old', 'replaced', 'other', 'retrieve_context'], self::names($registry));
            $context = $registry->get('retrieve_context');
            $other = $registry->get('other');
            $replacement = self::local('replaced');
            $registry->replace($replacement);
            $transport->queueNotification('notifications/tools/list_changed');

            self::assertSame('success', $agent->callToolResult('old')->status);

            self::assertSame(['local', 'new', 'replaced', 'other', 'retrieve_context'], self::names($registry));
            self::assertSame($local, $registry->get('local'));
            self::assertSame($replacement, $registry->get('replaced'));
            self::assertSame($other, $registry->get('other'));
            self::assertSame($context, $registry->get('retrieve_context'));
            self::assertSame('success', $agent->callToolResult('new')->status);
            self::assertSame('new', $transport->requests[3]['params']['name'] ?? null);
            $warnings = file_get_contents($log);
            self::assertIsString($warnings);
            self::assertStringContainsString('invalid tool name pattern', $warnings);
            self::assertStringContainsString('already registered: retrieve_context', $warnings);
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            unlink($log);
            $agent->cleanup();
        }
        self::assertSame(1, $transport->closeCalls);
    }

    public function testConfiguredOrderAndBufferedRefreshDuringConcurrentInitialization(): void
    {
        $firstStarted = new DeferredFuture();
        $finishFirst = new DeferredFuture();
        $secondListed = new DeferredFuture();
        $firstTransport = $this->createMock(McpTransport::class);
        $numberOfListings = 0;
        $firstTransport->expects(self::exactly(2))->method('request')->with('tools/list')->willReturnCallback(
            static function () use ($firstStarted, $finishFirst, &$numberOfListings): array {
                if (++$numberOfListings === 1) {
                    $firstStarted->complete();
                    $finishFirst->getFuture()->await();
                    return self::tools('stale');
                }

                return self::tools('fresh');
            },
        );
        $secondTransport = $this->createMock(McpTransport::class);
        $secondTransport->expects(self::once())->method('request')->with('tools/list')->willReturnCallback(
            static function () use ($secondListed): array {
                $secondListed->complete();
                return self::tools('second');
            },
        );
        $first = new TransportMcpClient($firstTransport);
        $second = new TransportMcpClient($secondTransport);
        $local = self::local('local');
        $initialization = async(static fn (): ToolRegistry => new ToolRegistry([$first, $second, $local]));
        $timeout = new TimeoutCancellation(2);
        try {
            $firstStarted->getFuture()->await($timeout);
            $secondListed->getFuture()->await($timeout);
            $first->refreshTools();
        } finally {
            $finishFirst->complete();
        }
        $registry = $initialization->await($timeout);
        self::assertSame(['local', 'fresh', 'second'], self::names($registry));
        self::assertSame('fresh', $first->cachedTools()[0]->name);
    }

    public function testEmptySlotsAndLastConsumerCleanup(): void
    {
        $firstTransport = new RecordingMcpTransport(['tools/list' => [self::tools(), self::tools('one'), self::tools('renamed')]]);
        $secondTransport = new RecordingMcpTransport(['tools/list' => [self::tools(), self::tools('two')]]);
        $first = new TransportMcpClient($firstTransport, new McpClientConfig(toolNamePrefix: 'prefix_'));
        $second = new TransportMcpClient($secondTransport);
        $registry = new ToolRegistry([self::local('local'), $first, $second]);
        $registry->add(self::local('late'));
        $second->refreshTools();
        self::assertSame(['local', 'two', 'late'], self::names($registry));
        $first->refreshTools();
        self::assertSame(['local', 'prefix_one', 'two', 'late'], self::names($registry));

        $secondRegistry = new ToolRegistry([$first]);
        $registry->removeProvider($first);
        self::assertSame(['local', 'two', 'late'], self::names($registry));
        self::assertSame(['prefix_renamed'], self::names($secondRegistry));
        self::assertSame(0, $firstTransport->closeCalls);
        $secondRegistry->removeProvider($first);
        self::assertSame([], $secondRegistry->all());
        self::assertSame(1, $firstTransport->closeCalls);
    }

    /** @return array{tools: list<array{name: string}>} */
    private static function tools(string ...$names): array
    {
        return ['tools' => array_map(static fn (string $name): array => ['name' => $name], array_values($names))];
    }

    private static function local(string $name): FunctionTool
    {
        return FunctionTool::fromCallable(static fn (): string => 'local response', $name);
    }

    /** @return list<string> */
    private static function names(ToolRegistry $registry): array
    {
        return array_map(static fn (Tool $tool): string => $tool->name(), $registry->all());
    }
}
