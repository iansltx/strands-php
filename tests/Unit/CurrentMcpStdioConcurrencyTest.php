<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Mcp\McpCancellationToken;
use Strands\Mcp\McpClientConfig;
use Strands\Mcp\McpConnectionException;
use Strands\Mcp\McpProgress;
use Strands\Mcp\McpProgressHandler;
use Strands\Mcp\McpRequestOptions;
use Strands\Mcp\StdioMcpTransport;
use Strands\Mcp\TransportMcpClient;

use function Amp\async;

final class CurrentMcpStdioConcurrencyTest extends TestCase
{
    public function testConcurrentCallsReceiveTheirOwnProgressAndOutOfOrderResults(): void
    {
        $transport = $this->transport(<<<'PHP'
            $first = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $second = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            foreach ([$second, $first] as $request) {
                $name = $request['params']['name'];
                echo json_encode(['jsonrpc'=>'2.0','method'=>'notifications/progress','params'=>[
                    'progressToken'=>$request['params']['_meta']['progressToken'], 'progress'=>1, 'message'=>$name,
                ]]), "\n";
                echo json_encode(['jsonrpc'=>'2.0','id'=>$request['id'],'result'=>['content'=>[['type'=>'text','text'=>$name]]]]), "\n";
                fflush(STDOUT);
            }
            PHP, handshake: true);
        $client = new TransportMcpClient($transport);
        $firstProgress = $this->createMock(McpProgressHandler::class);
        $firstProgress->expects(self::once())->method('handle')->with(self::callback(static fn (McpProgress $progress): bool => $progress->message === 'first'));
        $secondProgress = $this->createMock(McpProgressHandler::class);
        $secondProgress->expects(self::once())->method('handle')->with(self::callback(static fn (McpProgress $progress): bool => $progress->message === 'second'));
        try {
            $first = async(static fn () => $client->callTool('first', [], progress: $firstProgress));
            $second = async(static fn () => $client->callTool('second', [], progress: $secondProgress));
            self::assertSame('first', $first->await()->content[0]->toArray()['text']);
            self::assertSame('second', $second->await()->content[0]->toArray()['text']);
        } finally {
            $client->close();
        }
    }

    public function testProgressExtendsInactivityButOverallTimeoutStillApplies(): void
    {
        $transport = $this->transport(<<<'PHP'
            while (($line = fgets(STDIN)) !== false) {
                $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (!isset($request['id'])) { continue; }
                if ($request['method'] === 'wait') {
                    for ($i = 1; $i <= 4; $i++) {
                        usleep(100000);
                        echo json_encode(['jsonrpc'=>'2.0','method'=>'notifications/progress','params'=>[
                            'progressToken'=>$request['params']['_meta']['progressToken'], 'progress'=>$i,
                        ]]), "\n";
                        fflush(STDOUT);
                    }
                }
                echo json_encode(['jsonrpc'=>'2.0','id'=>$request['id'],'result'=>['complete'=>true]]), "\n";
                fflush(STDOUT);
            }
            PHP);
        try {
            $transport->request('ping');
            $params = ['_meta' => ['progressToken' => 'live']];
            $updates = [];
            $succeeded = $transport->requestWithOptions('wait', $params, new McpRequestOptions(
                250,
                resetTimeoutOnProgress: true,
                maxTotalTimeoutMilliseconds: 1500,
                onProgress: static function (array $progress) use (&$updates): void {
                    $updates[] = $progress['progress'];
                },
            ));
            self::assertSame(['complete' => true], $succeeded);
            self::assertSame([1, 2, 3, 4], $updates);

            $this->expectException(McpConnectionException::class);
            $this->expectExceptionMessage('Timed out');
            $transport->requestWithOptions('wait', $params, new McpRequestOptions(250, resetTimeoutOnProgress: true, maxTotalTimeoutMilliseconds: 300));
        } finally {
            $transport->close();
        }
    }

    public function testProgressCanCancelAnActiveCallWithoutClosingTheSession(): void
    {
        $transport = $this->transport(<<<'PHP'
            $call = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            echo json_encode(['jsonrpc'=>'2.0','method'=>'notifications/progress','params'=>[
                'progressToken'=>$call['params']['_meta']['progressToken'], 'progress'=>0,
            ]]), "\n";
            fflush(STDOUT);
            $cancel = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $next = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $cancelled = $cancel['method'] === 'notifications/cancelled' && $cancel['params']['requestId'] === $call['id'];
            echo json_encode(['jsonrpc'=>'2.0','id'=>$next['id'],'result'=>['content'=>[
                ['type'=>'text','text'=>$cancelled ? 'session reused' : 'invalid cancel'],
            ]]]), "\n";
            PHP, handshake: true);
        $token = new McpCancellationToken();
        $progress = $this->createMock(McpProgressHandler::class);
        $progress->expects(self::once())->method('handle')->willReturnCallback(static function () use ($token): void {
            $token->cancel();
        });
        $client = new TransportMcpClient($transport, new McpClientConfig(requestTimeoutSeconds: 2));
        try {
            $stopped = $client->callTool('wait', [], cancellation: $token, progress: $progress);
            self::assertTrue($stopped->isError);
            self::assertSame(true, $stopped->metadata['cancelled'] ?? null);
            $result = $client->callTool('next', []);
            self::assertSame('session reused', $result->content[0]->toArray()['text']);
        } finally {
            $client->close();
        }
    }

    private function transport(string $script, bool $handshake = false): StdioMcpTransport
    {
        if ($handshake) {
            $discover = <<<'PHP'
                $probe = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
                echo json_encode(['jsonrpc'=>'2.0','id'=>$probe['id'],'result'=>[
                    'supportedVersions'=>['2026-07-28'],
                ]]), "\n";
                fflush(STDOUT);
                PHP;
            $script = $discover . "\n" . $script;
        }

        return new StdioMcpTransport(PHP_BINARY, ['-r', $script], timeoutSeconds: 2);
    }
}
