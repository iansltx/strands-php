<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvokeOptions;
use Strands\Exceptions\StructuredOutputError;
use Strands\Hooks\AfterInvocationEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Messages\CachePointBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Models\LlamaCppModel;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelContentBlockStartEvent;
use Strands\Models\ModelContentBlockStopEvent;
use Strands\Models\ModelMessageStartEvent;
use Strands\Models\ModelMessageStopEvent;
use Strands\Models\OllamaModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Models\StreamOptions;
use Strands\Models\StructuredOutputRequest;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\CatalogReport;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\ScriptedModel;

final class StructuredOutputAndStatefulModelTest extends TestCase
{
    /** @return iterable<string, array{bool, string}> */
    public static function localFormats(): iterable
    {
        yield 'ollama' => [true, 'format'];
        yield 'llama.cpp' => [false, 'json_schema'];
    }

    #[DataProvider('localFormats')]
    public function testLocalStructuredOutputSendsTheSchemaToBothTheDecoderAndModel(bool $ollama, string $format): void
    {
        $history = [];
        $schema = [
            'type' => 'object',
            'required' => ['label'],
            'properties' => ['label' => ['type' => 'string', 'description' => 'Use the French film title.']],
        ];
        $response = static function (string $text) use ($ollama): Response {
            $message = ['role' => 'assistant', 'content' => $text];
            $body = $ollama ? ['done' => true, 'message' => $message] : ['choices' => [['message' => $message, 'finish_reason' => 'stop']]];

            return new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR));
        };
        $client = $this->mockClient([$response('{"label":"Amélie"}'), $response('{"label":"Nikita"}'), $response('plain text')], $history);
        $model = $ollama ? new OllamaModel(client: $client) : new LlamaCppModel(client: $client, additionalConfig: ['params' => ['grammar' => 'root ::= "plain text"']]);
        $system = [new TextBlock('Catalog films.'), new CachePointBlock(), new TextBlock('Use the original language.')];
        $stream = $model->structuredOutput(
            new StructuredOutputRequest('Film', $schema, CatalogReport::class),
            [Message::user('Catalog Amélie')],
            new StreamOptions(systemPrompt: $system),
        );
        iterator_to_array($stream, false);
        $result = $stream->getReturn();
        self::assertInstanceOf(CatalogReport::class, $result);
        self::assertSame('Amélie', $result->label);

        $agent = new Agent(new AgentConfig($model, systemPrompt: $system, structuredOutputSchema: $schema));
        self::assertSame(['label' => 'Nikita'], $agent->invoke('Catalog Nikita')->structuredOutput);
        iterator_to_array($model->stream([Message::user('ordinary request')]), false);
        foreach ([0, 1] as $index) {
            $body = json_decode((string) $history[$index]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($schema, $body[$format]);
            self::assertStringStartsWith("Catalog films.\n\nUse the original language.\n\nRespond with JSON", $body['messages'][0]['content']);
            self::assertStringContainsString('Use the French film title.', $body['messages'][0]['content']);
            if ($ollama) {
                self::assertFalse($body['stream']);
            } else {
                self::assertTrue($body['cache_prompt']);
                self::assertArrayNotHasKey('grammar', $body);
                self::assertArrayNotHasKey('response_format', $body);
            }
        }
        $plain = json_decode((string) $history[2]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey($format, $plain);
        if (!$ollama) {
            self::assertSame('root ::= "plain text"', $plain['grammar']);
        }
    }

    public function testDirectStructuredOutputValidatesToolPayloadAndRejectsFilteredContent(): void
    {
        $model = new ScriptedModel([
            Events::toolUse('structured_output', 'result', '{"label":"valid"}'),
            Events::text('{"label":"filtered"}', StopReason::ContentFiltered),
        ]);
        $request = new StructuredOutputRequest('result', [
            'type' => 'object', 'properties' => ['label' => ['type' => 'string']], 'required' => ['label'],
        ]);
        $stream = $model->structuredOutput($request, [Message::user('prompt')]);
        iterator_to_array($stream, false);
        self::assertSame(['label' => 'valid'], $stream->getReturn());

        $this->expectException(StructuredOutputError::class);
        $this->expectExceptionMessage(StopReason::ContentFiltered->value);
        iterator_to_array($model->structuredOutput($request, [Message::user('prompt')]), false);
    }

    public function testLegacyStructuredOutputWarnsAboutDroppedBlocksAndKeepsHistory(): void
    {
        $history = [Message::user('Catalog French movies.'), Message::assistant('Amélie is a choice.')];
        $model = new AgenticScriptedModel([Events::toolUse('structured_output', 'out', '{"label":"Amélie"}')]);
        $hooks = [];
        $agent = new Agent(new AgentConfig(
            model: $model,
            messages: $history,
            systemPrompt: [new TextBlock('Catalog films.'), new CachePointBlock(), new TextBlock('Use original titles.')],
            hooks: [
                BeforeInvocationEvent::class => static function (BeforeInvocationEvent $event) use (&$hooks): void {
                    $hooks[] = $event;
                },
                AfterInvocationEvent::class => static function (AfterInvocationEvent $event) use (&$hooks): void {
                    $hooks[] = $event;
                },
            ],
        ));
        $saved = $agent->messages();
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[$level][] = $message;

            return true;
        }, E_USER_DEPRECATED | E_USER_WARNING);
        try {
            $temporary = Message::user('Return the title.');
            $answer = $agent->structuredOutput(CatalogReport::class, [$temporary]);
        } finally {
            restore_error_handler();
        }

        self::assertInstanceOf(CatalogReport::class, $answer);
        self::assertSame('Amélie', $answer->label);
        self::assertSame([...$saved, $temporary], $model->inputs[0]);
        self::assertSame($saved, $agent->messages());
        self::assertSame("Catalog films.\n\nUse original titles.", $model->options[0]?->systemPrompt);
        self::assertInstanceOf(BeforeInvocationEvent::class, $hooks[0]);
        self::assertSame([$temporary], $hooks[0]->messages);
        self::assertInstanceOf(AfterInvocationEvent::class, $hooks[1]);
        self::assertNull($hooks[1]->error);
        self::assertCount(1, $warnings[E_USER_DEPRECATED]);
        self::assertCount(1, $warnings[E_USER_WARNING]);
        self::assertStringContainsString('cachePoint', $warnings[E_USER_WARNING][0]);
    }

    public function testLegacyStructuredOutputRequiresHistoryOrInputAndReleasesInvocationOnFailure(): void
    {
        $model = new AgenticScriptedModel([Events::text('ordinary reply')]);
        $agent = new Agent(new AgentConfig($model));
        set_error_handler(static fn (): bool => true, E_USER_DEPRECATED);
        try {
            try {
                $agent->structuredOutput(CatalogReport::class);
                self::fail('Structured output without a prompt or history was accepted.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('No conversation history or prompt', $error->getMessage());
            }
        } finally {
            restore_error_handler();
        }

        self::assertSame(0, $model->calls);
        self::assertFalse($agent->isInvoking());
        self::assertSame('ordinary reply', $agent->invoke('prompt')->text());
    }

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
