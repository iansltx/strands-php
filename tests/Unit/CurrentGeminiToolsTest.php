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
use Psr\Http\Message\RequestInterface;
use Strands\Messages\Message;
use Strands\Models\GeminiModel;
use Strands\Models\StreamOptions;
use Strands\Support\Json;
use Strands\Tools\ToolChoice;
use Strands\Tools\ToolSpec;

final class CurrentGeminiToolsTest extends TestCase
{
    /** @return iterable<string, array{bool, bool, bool}> */
    public static function toolCombinations(): iterable
    {
        foreach ([false, true] as $streaming) {
            foreach ([false, true] as $builtIn) {
                foreach ([false, true] as $functions) {
                    yield ($streaming ? 'SSE' : 'JSON') . ' built-in=' . (int) $builtIn . ' functions=' . (int) $functions
                        => [$streaming, $builtIn, $functions];
                }
            }
        }
    }

    #[DataProvider('toolCombinations')]
    public function testOnlyMixedToolsAutomaticallyEnableServerSideInvocations(bool $streaming, bool $builtIn, bool $functions): void
    {
        $requests = [];
        $config = $builtIn ? ['gemini_tools' => [['googleSearch' => new \stdClass()]]] : [];
        $model = $this->model($requests, $streaming, $config);
        $options = new StreamOptions(toolSpecs: $functions ? [new ToolSpec('lookup', 'Look up.')] : []);
        iterator_to_array($model->stream([Message::user('Hello')], $options));
        self::assertCount(1, $requests);
        $body = Json::decodeObject((string) $requests[0]->getBody());
        if ($builtIn && $functions) {
            self::assertSame(['includeServerSideToolInvocations' => true], $body['toolConfig']);
        } else {
            self::assertArrayNotHasKey('toolConfig', $body);
        }
        if (!$builtIn && !$functions) {
            self::assertArrayNotHasKey('tools', $body);
        } else {
            self::assertCount((int) $builtIn + (int) $functions, $body['tools']);
            if ($builtIn) {
                self::assertArrayHasKey('googleSearch', $body['tools'][0]);
            }
            if ($functions) {
                self::assertSame('lookup', $body['tools'][$builtIn ? 1 : 0]['functionDeclarations'][0]['name']);
            }
        }
        self::assertStringEndsWith($streaming ? ':streamGenerateContent' : ':generateContent', $requests[0]->getUri()->getPath());
        if ($streaming) {
            self::assertStringContainsString('alt=sse', $requests[0]->getUri()->getQuery());
        }
    }

    public function testMixedToolsPreservePerRequestFunctionCallingConfig(): void
    {
        foreach ([false, true] as $streaming) {
            $requests = [];
            $model = $this->model($requests, $streaming, ['geminiTools' => [['codeExecution' => new \stdClass()]]]);
            iterator_to_array($model->stream([Message::user('Hello')], new StreamOptions(
                toolSpecs: [new ToolSpec('lookup', 'Look up.')],
                toolChoice: ToolChoice::tool('lookup'),
            )));
            self::assertSame([
                'functionCallingConfig' => ['mode' => 'ANY', 'allowedFunctionNames' => ['lookup']],
                'includeServerSideToolInvocations' => true,
            ], Json::decodeObject((string) $requests[0]->getBody())['toolConfig']);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function explicitToolConfigs(): iterable
    {
        yield 'merge flag' => [
            ['functionCallingConfig' => ['mode' => 'NONE'], 'retrievalConfig' => ['latLng' => ['latitude' => 1, 'longitude' => 2]]],
            ['functionCallingConfig' => ['mode' => 'NONE'], 'retrievalConfig' => ['latLng' => ['latitude' => 1, 'longitude' => 2]], 'includeServerSideToolInvocations' => true],
        ];
        yield 'explicit false' => [
            ['functionCallingConfig' => ['mode' => 'NONE'], 'includeServerSideToolInvocations' => false],
            ['functionCallingConfig' => ['mode' => 'NONE'], 'includeServerSideToolInvocations' => false],
        ];
        yield 'explicit false in Python spelling' => [
            ['function_calling_config' => ['mode' => 'NONE'], 'include_server_side_tool_invocations' => false],
            ['functionCallingConfig' => ['mode' => 'NONE'], 'includeServerSideToolInvocations' => false],
        ];
        yield 'explicit true' => [
            ['includeServerSideToolInvocations' => true],
            ['includeServerSideToolInvocations' => true],
        ];
    }

    /**
     * @param array<string, mixed> $configured
     * @param array<string, mixed> $expected
     */
    #[DataProvider('explicitToolConfigs')]
    public function testFlagIsMergedAfterCallerParamsWithoutMutatingThem(array $configured, array $expected): void
    {
        foreach ([false, true] as $streaming) {
            foreach (['params', 'additionalRequestFields'] as $source) {
                $requests = [];
                $config = [
                    'geminiTools' => [['googleSearch' => new \stdClass()]],
                    'params' => ['temperature' => 0.5],
                ];
                $config[$source] = array_replace($config[$source] ?? [], ['toolConfig' => $configured]);
                $model = $this->model($requests, $streaming, $config);
                $original = $model->getConfig();
                iterator_to_array($model->stream([Message::user('Hello')], new StreamOptions(
                    toolSpecs: [new ToolSpec('lookup', 'Look up.')],
                    toolChoice: ToolChoice::tool('lookup'),
                )));
                $body = Json::decodeObject((string) $requests[0]->getBody());
                self::assertSame($expected, $body['toolConfig']);
                self::assertSame(['temperature' => 0.5], $body['generationConfig']);
                self::assertArrayNotHasKey('temperature', $body);
                self::assertSame(['type' => 'object'], $body['tools'][1]['functionDeclarations'][0]['parametersJsonSchema']);
                self::assertSame($original, $model->getConfig());
            }
        }
    }

    /**
     * @param list<RequestInterface> $requests
     * @param array<string, mixed> $config
     */
    private function model(array &$requests, bool $streaming, array $config): GeminiModel
    {
        $payload = ['candidates' => [['content' => ['parts' => [['text' => 'Done']]], 'finishReason' => 'STOP']]];
        $body = $streaming ? 'data: ' . Json::encode($payload) . "\n\n" : Json::encode($payload);
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], $body)]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        return new GeminiModel('test-key', client: new Client(['handler' => $stack]), additionalConfig: ['streaming' => $streaming] + $config);
    }
}
