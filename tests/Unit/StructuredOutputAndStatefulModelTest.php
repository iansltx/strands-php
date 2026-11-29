<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelContentBlockStartEvent;
use Strands\Models\ModelContentBlockStopEvent;
use Strands\Models\ModelMessageStartEvent;
use Strands\Models\ModelMessageStopEvent;
use Strands\Models\OpenAIResponsesModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class StructuredOutputAndStatefulModelTest extends TestCase
{
    public function testInvocationSchemaOverridesTheAgentDefault(): void
    {
        $default = ['type' => 'object', 'required' => ['value'], 'properties' => ['value' => ['type' => 'integer']]];
        $override = ['type' => 'object', 'required' => ['label'], 'properties' => ['label' => ['type' => 'string']]];
        $model = new ScriptedModel([
            Events::toolUse('structured_output', 'override', '{"label":"ready"}'),
            Events::toolUse('structured_output', 'default', '{"value":42}'),
        ]);
        $agent = new Agent(new AgentConfig($model, structuredOutputSchema: $default));

        self::assertSame(['label' => 'ready'], $agent->invoke('Label it', new InvokeOptions(structuredOutputSchema: $override))->structuredOutput);
        self::assertSame(['value' => 42], $agent->invoke('Calculate')->structuredOutput);
    }

    public function testStructuredOutputToolShortCircuitsToJsonMessage(): void
    {
        $model = new ScriptedModel([[
            new ModelMessageStartEvent(Role::Assistant),
            new ModelContentBlockStartEvent([
                'type' => 'toolUseStart',
                'name' => 'structured_output',
                'toolUseId' => 'structured-1',
            ]),
            new ModelContentBlockDeltaEvent([
                'type' => 'toolUseInputDelta',
                'input' => '{"answer":4}',
            ]),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent(StopReason::ToolUse),
        ]]);
        $agent = new Agent(new AgentConfig($model));
        $result = $agent->invoke('Return JSON', new InvokeOptions(
            structuredOutputSchema: [
                'type' => 'object',
                'required' => ['answer'],
                'properties' => ['answer' => ['type' => 'integer']],
            ],
        ));

        self::assertSame(['answer' => 4], $result->json());
        self::assertInstanceOf(\Strands\Messages\JsonBlock::class, $result->lastMessage->content[0]);
    }

    public function testStructuredOutputParsesFinalJsonTextAgainstSchema(): void
    {
        $agent = new Agent(new AgentConfig(
            new ScriptedModel([Events::text('{"answer":4}')]),
        ));
        $result = $agent->invoke('Return JSON', new InvokeOptions(
            structuredOutputSchema: [
                'type' => 'object',
                'required' => ['answer'],
                'properties' => ['answer' => ['type' => 'integer']],
            ],
        ));

        self::assertSame(['answer' => 4], $result->json());
    }

    public function testOpenAIResponsesModelPersistsResponseIdAndUsesPreviousResponseId(): void
    {
        $history = [];
        $client = $this->mockClient([
            new Response(200, [], json_encode([
                'id' => 'resp_1',
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => 'hello']],
                ]],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 2],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode([
                'id' => 'resp_2',
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => 'again']],
                ]],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 4],
            ], JSON_THROW_ON_ERROR)),
        ], $history);

        $agent = new Agent(new AgentConfig(
            model: new OpenAIResponsesModel(apiKey: 'test-key', client: $client, additionalConfig: ['stateful' => true]),
        ));

        $first = $agent->invoke('hello');
        self::assertSame('hello', $first->text());
        self::assertSame('resp_1', $agent->modelState->get('response_id'));
        self::assertSame([], $agent->messages());

        $second = $agent->invoke('again');
        self::assertSame('again', $second->text());

        $firstBody = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $secondBody = json_decode((string) $history[1]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('previous_response_id', $firstBody);
        self::assertSame('resp_1', $secondBody['previous_response_id']);
        self::assertSame('again', $secondBody['input'][0]['content'][0]['text']);
    }

    /**
     * @param list<Response> $responses
     * @param array<int, array<string, mixed>> $history
     * @param-out list<array<string, mixed>> $history
     */
    private function mockClient(array $responses, array &$history): Client
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        return new Client(['handler' => $stack, 'base_uri' => 'https://example.test']);
    }
}
