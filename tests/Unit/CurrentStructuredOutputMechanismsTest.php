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
use Strands\Agent\InvokeOptions;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\StructuredOutputError;
use Strands\Messages\Message;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockModel;
use Strands\Models\StreamOptions;
use Strands\Models\StructuredOutputRequest;
use Strands\Support\Json;
use Strands\Tools\StructuredOutputTool;
use Strands\Tools\ToolChoice;

final class CurrentStructuredOutputMechanismsTest extends TestCase
{
    public function testAnthropicAgentNegotiatesNativeOutputOnTheFormattingTurn(): void
    {
        $history = [];
        $model = new AnthropicModel(
            'test-key',
            'claude-structured-agent-test',
            client: self::client([
                self::anthropicText('{"name":"initial draft"}'),
                new Response(400, [], Json::encode(['error' => ['message' => 'tool_choice: type "tool" and "any" are not supported']])),
                self::anthropicText('{"name":null}'),
            ], $history),
            additionalConfig: [
                'maxTokens' => 1_024,
                'streaming' => false,
                'useNativeTokenCount' => false,
                'params' => ['thinking' => ['type' => 'adaptive'], 'output_config' => ['effort' => 'low']],
            ],
        );
        $agent = new Agent(new AgentConfig($model));
        $result = $agent->invoke('Find the answer.', new InvokeOptions(structuredOutputSchema: [
            'type' => 'object',
            'properties' => ['name' => ['type' => ['string', 'null'], 'enum' => ['actual', null]]],
            'required' => ['name'],
        ]));

        self::assertSame(['name' => null], $result->json());
        [$initial, $forced, $native] = self::bodies($history, 3);
        self::assertArrayNotHasKey('format', $initial['output_config']);
        self::assertSame(['type' => 'tool', 'name' => StructuredOutputTool::NAME], $forced['tool_choice']);
        self::assertArrayNotHasKey('thinking', $forced);
        self::assertSame(['type' => 'none'], $native['tool_choice']);
        self::assertSame(['type' => 'adaptive'], $native['thinking']);
        self::assertSame('low', $native['output_config']['effort']);
        self::assertFalse($native['output_config']['format']['schema']['additionalProperties']);
        self::assertSame(['actual', null], $native['output_config']['format']['schema']['properties']['name']['enum']);
        self::assertSame($forced['tools'], $native['tools']);
        self::assertSame(StructuredOutputRequest::DEFAULT_PROMPT, $native['messages'][2]['content'][0]['text']);
    }

    public function testBedrockLearnsModelAndSchemaRejectionsIndependently(): void
    {
        $history = [];
        $model = new BedrockModel(
            modelId: 'test.bedrock-structured-cache',
            region: 'us-west-2',
            accessKeyId: 'test-access',
            secretAccessKey: 'test-secret',
            client: self::client([
                new Response(400, [], Json::encode(['message' => "This model doesn't support the toolConfig.toolChoice"])),
                new Response(400, [], Json::encode(['message' => 'Schema is too complex'])),
                self::bedrockText('{"name":"answer"}'),
                self::bedrockText('{"name":"answer"}'),
                self::bedrockText('{"answer":7}'),
            ], $history),
            additionalConfig: [
                'streaming' => false,
                'additionalRequestFields' => ['thinking' => ['type' => 'adaptive']],
                'additionalArgs' => ['outputConfig' => ['other' => 'kept']],
            ],
        );
        $request = new StructuredOutputRequest('Name', ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]);
        $other = new StructuredOutputRequest('Answer', ['type' => 'object', 'properties' => ['answer' => ['type' => 'integer']]]);
        $messages = [Message::user('Respond with JSON')];
        foreach ([$request, $request, $other] as $schema) {
            iterator_to_array($model->stream($messages, new StreamOptions(
                toolChoice: ToolChoice::tool(StructuredOutputTool::NAME),
                structuredOutput: $schema,
            )));
        }

        [$forced, $native, $auto, $repeat, $unseen] = self::bodies($history, 5);
        self::assertSame(['tool' => ['name' => 'structured_output']], $forced['toolConfig']['toolChoice']);
        self::assertArrayNotHasKey('thinking', $forced['additionalModelRequestFields']);
        self::assertSame(['type' => 'adaptive'], $native['additionalModelRequestFields']['thinking']);
        self::assertSame('kept', $native['outputConfig']['other']);
        self::assertSame('Name', $native['outputConfig']['textFormat']['structure']['jsonSchema']['name']);
        self::assertFalse(Json::decodeObject($native['outputConfig']['textFormat']['structure']['jsonSchema']['schema'])['additionalProperties']);
        self::assertSame($auto, $repeat);
        self::assertSame(['auto' => []], $auto['toolConfig']['toolChoice']);
        self::assertSame(['other' => 'kept'], $auto['outputConfig']);
        self::assertSame('Answer', $unseen['outputConfig']['textFormat']['structure']['jsonSchema']['name']);
    }

    public function testNativeTextIsValidatedAgainstOriginalReferencedConstraints(): void
    {
        $history = [];
        $model = new AnthropicModel('test-key', 'claude-structured-original-schema-test', client: self::client([
            self::anthropicText('A result.'),
            self::anthropicText('{"count":1}'),
        ], $history), additionalConfig: [
            'maxTokens' => 1_024,
            'streaming' => false,
            'useNativeTokenCount' => false,
            'modelInfo' => ['capabilities' => ['forcedToolChoice' => false]],
        ]);
        $agent = new Agent(new AgentConfig($model, maxIterations: 2));
        $schema = [
            'type' => 'object',
            '$defs' => ['count' => ['type' => 'integer', 'minimum' => 2]],
            'properties' => ['count' => ['$ref' => '#/$defs/count']],
            'required' => ['count'],
        ];

        try {
            $agent->invoke('Count the entries.', new InvokeOptions(structuredOutputSchema: $schema));
            self::fail('Expected the original schema to reject the result.');
        } catch (StructuredOutputError $error) {
            self::assertStringContainsString('count (1) must be >= 2.', $error->getMessage());
        }
        $native = self::bodies($history, 2)[1]['output_config']['format']['schema'];
        self::assertSame(['$ref' => '#/$defs/count'], $native['properties']['count']);
        self::assertArrayNotHasKey('minimum', $native['$defs']['count']);
        self::assertStringContainsString('"minimum":2', $native['$defs']['count']['description']);
    }

    public function testBedrockSkipsNativeOutputWhenAFreeFormMapWouldLoseEntries(): void
    {
        $model = new BedrockModel(
            modelId: 'test.bedrock-structured-map',
            region: 'us-west-2',
            accessKeyId: 'test-access',
            secretAccessKey: 'test-secret',
            additionalConfig: ['modelInfo' => ['capabilities' => ['forcedToolChoice' => false]]],
        );
        $request = new StructuredOutputRequest('Map', [
            'type' => 'object',
            'properties' => ['items' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]],
        ]);
        $body = $model->formatRequest([Message::user('Map')], new StreamOptions(
            toolChoice: ToolChoice::tool(StructuredOutputTool::NAME),
            structuredOutput: $request,
        ));

        self::assertArrayHasKey('auto', $body['toolConfig']['toolChoice']);
        self::assertArrayNotHasKey('outputConfig', $body);
        self::assertSame($request->schema['properties'], $body['toolConfig']['tools'][0]['toolSpec']['inputSchema']['json']['properties']);
    }

    public function testUnrelatedAnthropicRequestErrorsAreNotRetried(): void
    {
        $history = [];
        $model = new AnthropicModel('test-key', 'claude-structured-error-test', client: self::client([
            new Response(400, [], Json::encode(['error' => ['message' => 'Your account cannot use this endpoint.']])),
        ], $history), additionalConfig: ['maxTokens' => 1_024]);

        try {
            iterator_to_array($model->stream([Message::user('test')], new StreamOptions(
                toolChoice: ToolChoice::tool(StructuredOutputTool::NAME),
                structuredOutput: new StructuredOutputRequest('Output', ['type' => 'object']),
            )));
            self::fail('Expected the provider error.');
        } catch (ModelException $error) {
            self::assertStringContainsString('Your account cannot use this endpoint.', $error->getMessage());
            self::assertCount(1, $history);
        }
    }

    private static function anthropicText(string $text): Response
    {
        return new Response(200, [], Json::encode(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']));
    }

    private static function bedrockText(string $text): Response
    {
        return new Response(200, [], Json::encode(['output' => ['message' => ['content' => [['text' => $text]]]], 'stopReason' => 'end_turn']));
    }

    /**
     * @param list<Response> $responses
     * @param list<RequestInterface> $history
     */
    private static function client(array $responses, array &$history): Client
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::tap(static function (RequestInterface $request) use (&$history): void {
            $history[] = $request;
        }));

        return new Client(['handler' => $handler]);
    }

    /**
     * @param list<RequestInterface> $history
     * @return list<array<string, mixed>>
     */
    private static function bodies(array $history, int $count): array
    {
        self::assertCount($count, $history);

        return array_map(static fn (RequestInterface $request): array => Json::decodeObject((string) $request->getBody()), $history);
    }
}
