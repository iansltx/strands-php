<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Messages\Message;
use Strands\Messages\StopReason;
use Strands\Models\GeminiModel;
use Strands\Models\Model;
use Strands\Models\ModelMessageStopEvent;
use Strands\Models\OpenAIModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Support\Json;

final class CurrentProviderFinishReasonTest extends TestCase
{
    /** @return iterable<string, array{string, StopReason}> */
    public static function providerFinishReasons(): iterable
    {
        yield 'OpenAI filter' => ['content_filter', StopReason::ContentFiltered];
        yield 'Gemini recitation' => ['RECITATION', StopReason::ContentFiltered];
        yield 'OpenAI length' => ['length', StopReason::MaxTokens];
        yield 'Bedrock filter' => ['content_filtered', StopReason::ContentFiltered];
        yield 'Anthropic length' => ['max_tokens', StopReason::MaxTokens];
        yield 'unknown reason' => ['unknown_reason', StopReason::EndTurn];
    }

    #[DataProvider('providerFinishReasons')]
    public function testProviderFinishReasonAliases(string $reason, StopReason $expected): void
    {
        self::assertSame($expected, StopReason::fromProvider($reason));
    }

    /** @return iterable<string, array{string, bool, StopReason}> */
    public static function openAiFinishReasons(): iterable
    {
        foreach ([false, true] as $streaming) {
            foreach (
                [
                'content_filter' => StopReason::ContentFiltered,
                'length' => StopReason::MaxTokens,
                'stop' => StopReason::EndTurn,
                ] as $reason => $expected
            ) {
                yield $reason . ($streaming ? ' SSE' : ' JSON') => [$reason, $streaming, $expected];
            }
        }
    }

    #[DataProvider('openAiFinishReasons')]
    public function testOpenAiFinishReasonsReachTheMessageStopEvent(string $reason, bool $streaming, StopReason $expected): void
    {
        $payload = ['choices' => [[
            'message' => ['role' => 'assistant', 'content' => 'Partial answer'],
            'delta' => ['content' => 'Partial answer'],
            'finish_reason' => $reason,
        ]]];
        $model = new OpenAIModel(
            'test-key',
            client: $this->mockClient($streaming ? $this->sse([$payload]) : Json::encode($payload)),
            additionalConfig: ['streaming' => $streaming],
        );
        $this->assertStopReason($model, $expected);
    }

    #[DataProvider('openAiFinishReasons')]
    public function testChatToolCallsPreserveProviderCutoffReasons(string $reason, bool $streaming, StopReason $expected): void
    {
        $tool = ['index' => 0, 'id' => 'call-a', 'function' => ['name' => 'lookup', 'arguments' => '{"x":2}']];
        $payload = ['choices' => [[
            $streaming ? 'delta' : 'message' => ['tool_calls' => [$tool]],
            'finish_reason' => $reason,
        ]]];
        $model = new OpenAIModel(
            'test-key',
            client: $this->mockClient($streaming ? $this->sse([$payload]) : Json::encode($payload)),
            additionalConfig: ['streaming' => $streaming],
        );
        $this->assertStopReason($model, $expected === StopReason::EndTurn ? StopReason::ToolUse : $expected);
    }

    /** @return iterable<string, array{string, bool, StopReason}> */
    public static function geminiFinishReasons(): iterable
    {
        foreach ([false, true] as $streaming) {
            foreach (
                [
                'RECITATION' => StopReason::ContentFiltered,
                'MAX_TOKENS' => StopReason::MaxTokens,
                'STOP' => StopReason::EndTurn,
                ] as $reason => $expected
            ) {
                yield $reason . ($streaming ? ' SSE' : ' JSON') => [$reason, $streaming, $expected];
            }
        }
    }

    #[DataProvider('geminiFinishReasons')]
    public function testGeminiRecitationReachesTheMessageStopEvent(string $reason, bool $streaming, StopReason $expected): void
    {
        $payload = ['candidates' => [['content' => ['parts' => [['text' => 'Partial answer']]], 'finishReason' => $reason]]];
        $model = new GeminiModel(
            'test-key',
            client: $this->mockClient($streaming ? $this->sse([$payload]) : Json::encode($payload)),
            additionalConfig: ['streaming' => $streaming],
        );
        $this->assertStopReason($model, $expected);
    }

    /** @return iterable<string, array{?string, bool, bool, StopReason}> */
    public static function responsesFinishReasons(): iterable
    {
        foreach ([false, true] as $streaming) {
            foreach ([false, true] as $toolUse) {
                foreach ([null, 'content_filter', 'max_output_tokens', 'unknown_reason'] as $reason) {
                    $expected = match ($reason) {
                        'content_filter' => StopReason::ContentFiltered,
                        'max_output_tokens' => StopReason::MaxTokens,
                        default => $toolUse ? StopReason::ToolUse : StopReason::EndTurn,
                    };
                    $name = ($reason ?? 'completed') . ($toolUse ? ' with tool' : ' text only') . ($streaming ? ' SSE' : ' JSON');
                    yield $name => [$reason, $toolUse, $streaming, $expected];
                }
            }
        }
    }

    #[DataProvider('responsesFinishReasons')]
    public function testResponsesIncompleteReasonsTakePrecedenceOverToolUse(
        ?string $reason,
        bool $toolUse,
        bool $streaming,
        StopReason $expected,
    ): void {
        $this->assertStopReason($this->responsesModel($reason, $toolUse, $streaming), $expected);
    }

    /** @return iterable<string, array{string, bool, StopReason}> */
    public static function truncatedToolResponses(): iterable
    {
        foreach ([false, true] as $streaming) {
            yield 'filtered' . ($streaming ? ' SSE' : ' JSON') => ['content_filter', $streaming, StopReason::ContentFiltered];
            yield 'length' . ($streaming ? ' SSE' : ' JSON') => ['max_output_tokens', $streaming, StopReason::MaxTokens];
        }
    }

    #[DataProvider('truncatedToolResponses')]
    public function testResponsesTruncatedToolArgumentsDoNotChangeTheFinishReason(
        string $reason,
        bool $streaming,
        StopReason $expected,
    ): void {
        $this->assertStopReason($this->responsesModel($reason, true, $streaming, '{"q":'), $expected);
    }

    public function testFilteredResponsesWithValidToolArgumentsAggregateAsFiltered(): void
    {
        foreach ([false, true] as $streaming) {
            $stream = $this->responsesModel('content_filter', true, $streaming)->streamAggregated([Message::user('Hello')]);
            iterator_to_array($stream, false);
            self::assertSame(StopReason::ContentFiltered, $stream->getReturn()->stopReason);
            self::assertSame('call-1', $stream->getReturn()->message->toolUses()[0]->toolUseId);
        }
    }

    private function responsesModel(
        ?string $reason,
        bool $toolUse,
        bool $streaming,
        string $arguments = '{"q":"value"}',
    ): OpenAIResponsesModel {
        $tool = ['type' => 'function_call', 'name' => 'lookup', 'call_id' => 'call-1', 'arguments' => $arguments];
        $response = [
            'id' => 'response-1',
            'status' => $reason === null ? 'completed' : 'incomplete',
            'output' => $toolUse ? [$tool] : [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Partial answer']]]],
        ];
        if ($reason !== null) {
            $response['incomplete_details'] = ['reason' => $reason];
        }
        $events = $toolUse ? [
            ['type' => 'response.output_item.added', 'item' => $tool],
            ['type' => 'response.function_call_arguments.delta', 'delta' => $arguments],
        ] : [
            ['type' => 'response.output_text.delta', 'delta' => 'Partial answer'],
        ];
        $events[] = ['type' => $reason === null ? 'response.completed' : 'response.incomplete', 'response' => $response];

        return new OpenAIResponsesModel(
            'test-key',
            client: $this->mockClient($streaming ? $this->sse($events) : Json::encode($response)),
            additionalConfig: ['streaming' => $streaming],
        );
    }

    private function assertStopReason(Model $model, StopReason $expected): void
    {
        $stops = [];
        foreach ($model->stream([Message::user('Hello')]) as $event) {
            if ($event instanceof ModelMessageStopEvent) {
                $stops[] = $event->stopReason;
            }
        }
        self::assertSame([$expected], $stops);
    }

    private function mockClient(string $body): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $body)]))]);
    }

    /** @param list<array<string, mixed>> $events */
    private function sse(array $events): string
    {
        return implode('', array_map(static fn(array $event): string => 'data: ' . Json::encode($event) . "\n\n", $events));
    }
}
