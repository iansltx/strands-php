<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\A2A\A2AAgent;
use Strands\A2A\A2AInterrupts;
use Strands\A2A\AgentExecutor;
use Strands\A2A\HttpHandler;
use Strands\A2A\HttpRequest;
use Strands\A2A\HttpResponse;
use Strands\A2A\Server;
use Strands\Agent\InvokeOptions;
use Strands\Interrupt\Interrupt;
use Strands\Messages\JsonBlock;
use Strands\Messages\StopReason;
use Strands\Support\Json;
use Strands\Tests\Fixtures\A2A\A2AInterruptFakeAgent;

final class CurrentA2ARemoteInterruptTest extends TestCase
{
    #[DataProvider('roundTrips')]
    public function testRealHandlerRoundTripThroughGuzzleMock(bool $streaming, mixed $answer): void
    {
        $pending = [new Interrupt('human-approval-42', 'approval', ['question' => 'Proceed?'])];
        $local = (new A2AInterruptFakeAgent())->interruptOnConversational()->advertises($pending);
        $handler = new HttpHandler(new Server([new AgentExecutor($local)]));
        $requests = [];
        $respond = static function (RequestInterface $request) use ($handler, $local, $pending, &$requests): Response {
            $requests[] = $request;
            $response = $handler->handle(new HttpRequest(
                $request->getMethod(),
                $request->getUri()->getPath(),
                (string) $request->getBody(),
            ));
            if (count($requests) === 2) {
                $local->park($pending);
            }

            return new Response($response->statusCode, $response->headers, $response->body);
        };
        $remote = A2AAgent::remote('https://remote.test', client: new Client([
            'handler' => HandlerStack::create(new MockHandler([$respond, $respond, $respond])),
        ]));
        $task = $streaming ? $remote->streamTask('May I proceed?') : null;
        if ($task !== null) {
            iterator_to_array($task);
            $parked = $task->getReturn();
        } else {
            $parked = $remote->invokeTask('May I proceed?');
        }
        $result = $parked->toAgentResult();
        self::assertSame(StopReason::Interrupt, $result->stopReason);
        self::assertCount(1, $result->interrupts);
        self::assertInstanceOf(Interrupt::class, $result->interrupts[0]);
        self::assertSame('human-approval-42', $result->interrupts[0]->id);
        self::assertSame('approval', $result->interrupts[0]->name);
        self::assertSame(['question' => 'Proceed?'], $result->interrupts[0]->reason);
        self::assertSame('done', $result->text());
        self::assertStringContainsString(
            'Agent requires input:',
            $parked->metadata['a2aTask']['status']['message']['parts'][0]['text'],
        );
        $input = [new JsonBlock(['interruptResponse' => [
            'interruptId' => $result->interrupts[0]->id,
            'response' => $answer,
        ]])];
        $metadata = [
            'a2aTaskId' => $parked->taskId,
            'a2aContextId' => $parked->metadata['a2aContextId'],
        ];
        if ($streaming) {
            $resumed = $remote->streamTask($input, metadata: $metadata);
            iterator_to_array($resumed);
            $completed = $resumed->getReturn()->toAgentResult();
        } else {
            $completed = $remote->invokeTask($input, metadata: $metadata)->toAgentResult();
        }
        self::assertSame(StopReason::EndTurn, $completed->stopReason);
        self::assertSame([], $completed->interrupts);
        self::assertSame(A2AInterruptFakeAgent::RESUMED_TEXT, $completed->text());
        self::assertSame([[['interruptId' => 'human-approval-42', 'response' => $answer]]], $local->resumes);
        $wire = Json::decodeObject((string) $requests[2]->getBody());
        self::assertSame($parked->taskId, $wire['message']['taskId']);
        self::assertSame($metadata['a2aContextId'], $wire['message']['contextId']);
        self::assertSame([
            'kind' => 'data',
            'data' => ['interruptResponse' => ['interruptId' => 'human-approval-42', 'response' => $answer]],
        ], $wire['message']['parts'][0]);
    }

    /** @return iterable<string, array{bool, mixed}> */
    public static function roundTrips(): iterable
    {
        yield 'invoke false' => [false, false];
        yield 'invoke zero' => [false, 0];
        yield 'stream false' => [true, false];
        yield 'stream zero' => [true, 0];
    }

    public function testInvokeReadsStatusAdvertisementEvenWithArtifactText(): void
    {
        $task = $this->task();
        $task['artifacts'] = [['artifactId' => 'draft', 'parts' => [['kind' => 'text', 'text' => 'draft intact']]]];
        $remote = $this->remote(HttpResponse::json(['task' => $task]));
        $result = $remote->invoke('start', new InvokeOptions(invocationState: ['caller' => 42]));
        self::assertSame('draft intact', $result->text());
        self::assertSame('approval-id', $result->interrupts[0]->id);
        self::assertSame(0, $result->interrupts[0]->reason);
        self::assertSame(['caller' => 42], $result->invocationState);
        self::assertSame(['caller' => 42], $result->state);
    }

    #[DataProvider('streamShapes')]
    public function testStreamPreservesStatusMetadataAndArtifactChunks(string $shape): void
    {
        $task = $this->task();
        $update = ['taskId' => 'task-1', 'status' => $task['status']];
        $artifact = static fn(string $text, bool $append): array => ['artifactUpdate' => [
            'artifact' => ['artifactId' => 'draft', 'parts' => [['text' => $text]]],
            'append' => $append,
        ]];
        $events = match ($shape) {
            'status-only' => [['statusUpdate' => $update]],
            'terminal-task' => [['task' => $task]],
            'status-after-working-task' => [
                ['task' => ['id' => 'task-1', 'status' => ['state' => 'working']]],
                ['statusUpdate' => $update],
            ],
            'terminal-task-without-message' => [
                ['statusUpdate' => $update],
                ['task' => ['id' => 'task-1', 'status' => ['state' => 'input_required']]],
            ],
            'text-only-status' => [
                ['statusUpdate' => $update],
                ['statusUpdate' => ['taskId' => 'task-1', 'status' => [
                    'state' => 'input_required', 'message' => ['parts' => [['text' => 'Please approve again']]],
                ]]],
            ],
            'repeated-status' => [
                ['statusUpdate' => $update],
                ['statusUpdate' => ['taskId' => 'task-1', 'status' => ['state' => 'input_required']]],
            ],
            default => [$artifact('draft ', false), $artifact('intact', true), ['statusUpdate' => $update]],
        };
        $remote = $this->remote(HttpResponse::eventStream($events));
        $stream = $remote->stream('start', new InvokeOptions(invocationState: ['caller' => true]));
        self::assertCount(count($events), iterator_to_array($stream));
        $result = $stream->getReturn();
        self::assertSame(StopReason::Interrupt, $result->stopReason);
        self::assertSame('approval-id', $result->interrupts[0]->id);
        self::assertSame(0, $result->interrupts[0]->reason);
        self::assertSame(['caller' => true], $result->invocationState);
        self::assertStringContainsString($shape === 'artifacts-without-task' ? 'draft intact' : 'Please approve', $result->text());
    }

    /** @return iterable<string, array{string}> */
    public static function streamShapes(): iterable
    {
        foreach (['status-only', 'terminal-task', 'status-after-working-task', 'terminal-task-without-message', 'repeated-status', 'text-only-status', 'artifacts-without-task'] as $shape) {
            yield $shape => [$shape];
        }
    }

    public function testCompletedSnapshotDoesNotRetainOldInterrupts(): void
    {
        $remote = $this->remote(HttpResponse::eventStream([
            ['statusUpdate' => ['status' => $this->task()['status']]],
            ['task' => ['id' => 'task-1', 'status' => ['state' => 'completed', 'message' => ['parts' => [['text' => 'done']]]]]],
        ]));
        $stream = $remote->stream('start');
        iterator_to_array($stream);
        self::assertSame(StopReason::EndTurn, $stream->getReturn()->stopReason);
        self::assertSame([], $stream->getReturn()->interrupts);
        self::assertSame('done', $stream->getReturn()->text());
    }

    public function testOrdinaryDataAndNonInputRequiredMessagesDoNotBecomeInterrupts(): void
    {
        foreach (['completed', 'auth_required', 'input_required'] as $state) {
            $task = $this->task();
            $task['status']['state'] = $state;
            if ($state === 'input_required') {
                $task['status']['message']['parts'] = [
                    ['kind' => 'data', 'data' => ['customer' => ['interrupts' => [['interruptId' => 'nested']]]]],
                    ['kind' => 'text', 'data' => ['interrupts' => 'not a DataPart'], 'text' => 'ordinary'],
                ];
            }
            $result = $this->remote(HttpResponse::json(['task' => $task]))->invoke('start');
            self::assertSame([], $result->interrupts);
            self::assertNotSame('', $result->text());
        }
    }

    #[DataProvider('malformedAdvertisements')]
    public function testMalformedAdvertisementFailsClosed(mixed $advertisement): void
    {
        $task = $this->task();
        $task['status']['message']['parts'][1]['data']['interrupts'] = $advertisement;
        $this->expectException(\UnexpectedValueException::class);
        $this->remote(HttpResponse::json(['task' => $task]))->invoke('start');
    }

    /** @return iterable<int|string, array{mixed}> */
    public static function malformedAdvertisements(): iterable
    {
        $valid = ['interruptId' => 'valid-id', 'name' => 'approval', 'reason' => null];
        yield 'scalar list' => ['invalid'];
        yield 'object not list' => [['id' => $valid]];
        foreach ([null, [], 'bad', ['interruptId' => 42, 'name' => 'approval', 'reason' => null], ['interruptId' => '', 'name' => 'approval', 'reason' => null], ['interruptId' => 'id', 'name' => '', 'reason' => null], ['interruptId' => 'id', 'name' => 'approval']] as $entry) {
            yield [[$valid, $entry]];
        }
        yield 'duplicate' => [[$valid, $valid]];
    }

    /** @return array{id: string, status: array{state: string, message: array{parts: list<array<string, mixed>>}}} */
    private function task(): array
    {
        return [
            'id' => 'task-1',
            'status' => [
                'state' => 'TASK_STATE_INPUT_REQUIRED',
                'message' => ['parts' => array_merge(
                    [['kind' => 'text', 'text' => 'Please approve']],
                    A2AInterrupts::advertisementParts([new Interrupt('approval-id', 'approval', 0)]),
                )],
            ],
        ];
    }

    private function remote(HttpResponse $response): A2AAgent
    {
        $card = [
            'name' => 'Remote',
            'supportedInterfaces' => [['url' => 'https://remote.test/a2a', 'protocolBinding' => 'HTTP+JSON']],
            'capabilities' => ['streaming' => true],
        ];

        return A2AAgent::remote('https://remote.test', client: new Client([
            'handler' => HandlerStack::create(new MockHandler([
                new Response(200, [], Json::encode($card)),
                new Response($response->statusCode, $response->headers, $response->body),
            ])),
        ]));
    }
}
