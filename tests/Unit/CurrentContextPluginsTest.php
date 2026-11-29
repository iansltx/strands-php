<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Harness\EnvironmentContext;
use Strands\Messages\InjectedBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Models\AnthropicModel;
use Strands\Sandbox\ExecuteOptions;
use Strands\Sandbox\ExecutionResult;
use Strands\Sandbox\FileInfo;
use Strands\Sandbox\Sandbox;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\VendedPlugins\Todos;

final class CurrentContextPluginsTest extends TestCase
{
    public function testTodosPersistAndRefreshAtTheConfiguredInterval(): void
    {
        $model = new AgenticScriptedModel([Events::text('Okay')]);
        $agent = new Agent(new AgentConfig($model, plugins: [new Todos(reminderInterval: 2)]));
        $todos = [
            ['content' => 'Run tests', 'activeForm' => 'Running tests', 'status' => 'in_progress'],
            ['content' => 'Write notes', 'activeForm' => 'Writing notes', 'status' => 'pending'],
        ];
        self::assertSame("2 todos remaining\n  [in_progress] Running tests\n  [pending] Write notes", $agent->callTool('todo_write', ['todos' => $todos]));
        self::assertSame($todos, $agent->takeSnapshot()->appState['todos']);
        $agent->invoke('First');
        $agent->invoke('Second');
        $agent->invoke('Third');
        self::assertStringContainsString('Your current todo list:', $model->inputs[0][0]->text());
        self::assertSame('First', $model->inputs[1][0]->text());
        self::assertSame('Second', $model->inputs[1][2]->text());
        self::assertStringContainsString('Your current todo list:', $model->inputs[2][4]->text());
        self::assertInstanceOf(InjectedBlock::class, $agent->messages()[4]->content[1]);

        self::assertSame('error', $agent->callToolResult('todo_write', [
            'todos' => [['content' => 'Bad', 'activeForm' => 'Bad', 'status' => 'invalid']],
        ])->status);
        self::assertSame($todos, $agent->appState->get('todos'));
        self::assertSame('Todo list cleared', $agent->callTool('todo_write', ['todos' => []]));
        self::assertFalse($agent->appState->has('todos'));
    }

    public function testEnvironmentProbesTheConfiguredSandboxOnce(): void
    {
        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->method('getTools')->willReturn([]);
        $sandbox->expects(self::exactly(3))->method('execute')->willReturnCallback(
            static function (string $command, ?ExecuteOptions $options): ExecutionResult {
                if ($command === 'echo "${PSEdition}"') {
                    self::assertSame(30.0, $options?->timeout);
                }

                return new ExecutionResult(0, match ($command) {
                    'echo "${PSEdition}"' => '',
                    'uname -s' => 'Linux',
                    'echo "$PWD"' => '/remote/project',
                    default => throw new \LogicException('Unexpected probe.'),
                }, '');
            },
        );
        $sandbox->expects(self::once())->method('readText')->with('AGENTS.md')->willReturn('Project instructions.');
        $sandbox->method('listFiles')->willReturnMap([
            ['.', [
                new FileInfo('README.md', false),
                new FileInfo('src', true),
                new FileInfo('vendor', true),
            ]],
            ['src', [new FileInfo('AGENTS.md', false)]],
        ]);
        $model = new AgenticScriptedModel([Events::text('Okay')]);
        $agent = new Agent(new AgentConfig($model, plugins: [new EnvironmentContext()], sandbox: $sandbox));
        $agent->invoke('First');
        $agent->invoke('Second');

        $sent = $model->inputs[1][2]->text();
        self::assertStringContainsString('Platform: Linux', $sent);
        self::assertStringContainsString('Working directory: /remote/project', $sent);
        self::assertStringContainsString('Project instructions.', $sent);
        self::assertStringContainsString('src/AGENTS.md', $sent);
        self::assertStringContainsString('README.md', $sent);
        self::assertSame('First', $model->inputs[1][0]->text());
    }

    public function testAnthropicSendsScopedInjectionsWithTheTurnThatReadThem(): void
    {
        $reply = Json::encode(['content' => [['type' => 'text', 'text' => 'done']], 'stop_reason' => 'end_turn']);
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], $reply)]));
        $request = [];
        $stack->push(Middleware::mapRequest(static function (RequestInterface $wire) use (&$request): RequestInterface {
            $request = Json::decodeObject((string) $wire->getBody());

            return $wire;
        }));
        $model = new AnthropicModel('key', 'claude-sonnet-5-5', new Client(['handler' => $stack]));
        self::assertTrue($model->modelInfo()->capabilities->temporaryMessages);
        iterator_to_array($model->stream([
            Message::user([new TextBlock('First'), new InjectedBlock('first reminder', 'test')]),
            Message::assistant('reply'),
            Message::user([new TextBlock('Second'), new InjectedBlock('second reminder', 'test')]),
            Message::user([new TextBlock('Third'), new InjectedBlock('third reminder', 'test')]),
        ]));

        self::assertSame(['user', 'system', 'assistant', 'user', 'user', 'system'], array_column($request['messages'], 'role'));
        self::assertSame('first reminder', $request['messages'][1]['content'][0]['text']);
        self::assertSame('third reminder', $request['messages'][5]['content'][0]['text']);
        self::assertSame('next_user_message', $request['messages'][5]['clear_at']);
        self::assertStringNotContainsString('second reminder', Json::encode($request));
    }
}
