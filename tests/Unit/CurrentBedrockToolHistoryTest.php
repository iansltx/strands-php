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
use Strands\Exceptions\ModelException;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\BedrockModel;
use Strands\Models\StreamOptions;
use Strands\Support\Json;
use Strands\Tools\ToolSpec;

final class CurrentBedrockToolHistoryTest extends TestCase
{
    private const string REJECTION = 'Conversation blocks and tool result blocks cannot be provided in the same turn.';

    public function testPriorToolTrafficGetsAPlaceholderWhenNoToolsAreSupplied(): void
    {
        $requests = [];
        $model = self::model($requests);
        $messages = self::toolHistory();

        $without = $model->formatRequest($messages);
        self::assertCount(1, $without['toolConfig']['tools']);
        $spec = $without['toolConfig']['tools'][0]['toolSpec'];
        self::assertSame('noop', $spec['name']);
        self::assertSame('object', $spec['inputSchema']['json']['type']);

        $with = $model->formatRequest($messages, new StreamOptions(toolSpecs: [new ToolSpec('lookup', 'Lookup')]));
        self::assertCount(1, $with['toolConfig']['tools']);
        self::assertSame('lookup', $with['toolConfig']['tools'][0]['toolSpec']['name']);
        self::assertArrayNotHasKey('toolConfig', $model->formatRequest([Message::user('ordinary prompt')]));
    }

    public function testBedrockRetriesTheKnownValidationErrorAndSeparatesOnlyTheModelThatNeededIt(): void
    {
        $requests = [];
        $model = self::model($requests, self::validationError(self::REJECTION), self::success(), self::success());
        $messages = self::toolHistory();
        $original = $model->formatRequest($messages)['messages'];

        iterator_to_array($model->stream($messages), false);
        iterator_to_array($model->stream($messages), false);

        self::assertCount(3, $requests);
        self::assertSame($original, self::wire($requests[0])['messages']);
        $separated = self::wire($requests[1])['messages'];
        self::assertSame([
            ...array_slice($original, 0, 3),
            ['role' => 'assistant', 'content' => [['text' => 'Tool result received.']]],
            $original[3],
        ], $separated);
        self::assertSame($separated, self::wire($requests[2])['messages']);
        self::assertSame('follow-up', $messages[3]->text());
        $model->updateConfig(['modelId' => 'us.meta.llama3-3-70b-instruct-v1:0']);
        self::assertCount(4, $model->formatRequest($messages)['messages']);
    }

    #[DataProvider('noRetryCases')]
    public function testBedrockDoesNotResendWhenTheErrorOrHistoryDoesNotMatch(string $message, bool $adjacent, string $type): void
    {
        $requests = [];
        $model = self::model($requests, self::validationError($message, $type), self::success());
        $history = $adjacent ? self::toolHistory() : [Message::user('ordinary prompt')];

        try {
            iterator_to_array($model->stream($history), false);
            self::fail('Expected the original error.');
        } catch (ModelException) {
            self::assertCount(1, $requests);
        }
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function noRetryCases(): iterable
    {
        yield 'unrelated validation' => ['Unknown input field.', true, 'ValidationException'];
        yield 'no adjacent user turns' => [self::REJECTION, false, 'ValidationException'];
        yield 'wrong error type' => [self::REJECTION, true, 'AccessDeniedException'];
    }

    /** @return list<Message> */
    private static function toolHistory(): array
    {
        return [
            Message::user('original prompt'),
            Message::assistant(new ToolUseBlock('lookup', 'call-1', ['term' => 'example'])),
            Message::user(new ToolResultBlock('call-1', 'success', [new TextBlock('found')])),
            Message::user('follow-up'),
        ];
    }

    /** @param list<RequestInterface> $requests */
    private static function model(array &$requests, Response ...$responses): BedrockModel
    {
        $stack = HandlerStack::create(new MockHandler(array_values($responses)));
        $stack->push(Middleware::tap(static function (RequestInterface $request) use (&$requests): void {
            $requests[] = $request;
        }));

        return new BedrockModel(
            'us.meta.llama4-maverick-17b-instruct-v1:0',
            region: 'us-east-1',
            accessKeyId: 'test',
            secretAccessKey: 'test-secret',
            client: new Client(['handler' => $stack]),
        );
    }

    private static function validationError(string $message, string $type = 'ValidationException'): Response
    {
        return new Response(400, ['x-amzn-errortype' => $type], Json::encode(['message' => $message]));
    }

    private static function success(): Response
    {
        return new Response(200, [], '{"output":{"message":{"content":[{"text":"ok"}]}},"stopReason":"end_turn"}');
    }

    /** @return array<string, mixed> */
    private static function wire(RequestInterface $request): array
    {
        return Json::decodeObject((string) $request->getBody());
    }
}
