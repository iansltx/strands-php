<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Decisions\DecisionsAPIDecisionModel;
use Strands\Decisions\HttpDecisionModel;
use Strands\Decisions\Question;
use Strands\Decisions\SageMakerDecisionModel;
use Strands\Decisions\TypeSafeDecisionModel;
use Strands\Decisions\Uncertain;
use Strands\Exceptions\ContextWindowOverflowError;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelThrottledError;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Models\Routing\ClassifierStrategy;
use Strands\Models\Routing\ModelRouter;
use Strands\Models\Routing\RoutingCandidate;
use Strands\Support\AwsSignatureV4;
use Strands\Support\Json;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;

final class CurrentSystemOneDecisionModelTest extends TestCase
{
    public function testHttpDecisionSerializesStateAndReturnsDistributionsAndUncertainty(): void
    {
        $transactions = [];
        $client = $this->mockClient([new Response(200, [], '{"model":"service-model","answers":{"0":{"type":"noul","noul":0.51},"positive":{"type":"noul","noul":0.51},"color":{"type":"choice","choice":"0","probabilities":{"0":0.8,"1":0.2},"confidence":0.62}},"usage":{"input_tokens":6,"output_tokens":2}}')], $transactions);
        $decision = new HttpDecisionModel('https://decider.example/v1/systemone', client: $client);
        $result = $decision->ask([Message::user('Evidence')], [
            0 => new Question('Is this certain?'),
            'positive' => new Question('Is it positive?', uncertainty: false),
            'color' => new Question('Choose a color code.', ['0', '1'], minConfidence: 0.6),
        ]);

        self::assertInstanceOf(Uncertain::class, $result->answers[0]);
        self::assertTrue($result->answers['positive']);
        self::assertSame('0', $result->answers['color']);
        self::assertSame(8, $result->usage?->totalTokens());
        self::assertSame('http', $result->metadata->providerName);
        self::assertSame('service-model', $result->metadata->modelId);
        self::assertSame(0.62, $result->metadata->confidence['color'] ?? null);
        self::assertSame(0.8, $result->metadata->probabilities['color'][0] ?? null);
        self::assertSame(0.51, $result->metadata->probabilities[0]['true'] ?? null);
        $request = $transactions[0]['request'];
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertJsonStringEqualsJsonString('{"state":[{"role":"user","content":[{"text":"Evidence"}]}],"questions":{"0":{"type":"noul","instructions":"Is this certain?"},"positive":{"type":"noul","instructions":"Is it positive?"},"color":{"type":"choice","instructions":"Choose a color code.","criteria":{"0":null,"1":null}}}}', (string) $request->getBody());
    }

    public function testHostedProvidersSendTheirOwnCredentialsAndEnforceLimits(): void
    {
        $transactions = [];
        $result = new Response(200, [], '{"model":"resolved","answers":{"x":{"type":"noul","noul":0.99}}}');
        $client = $this->mockClient([$result, $result], $transactions);
        $questions = ['x' => new Question('Does it apply?')];
        $typesafe = new TypeSafeDecisionModel('fixture-typesafe', client: $client);
        $decisions = new DecisionsAPIDecisionModel('fixture-decisions', client: $client);
        self::assertTrue($typesafe->ask('state', $questions)->answers['x']);
        self::assertTrue($decisions->ask('state', $questions)->answers['x']);
        self::assertSame('https://api.typesafe.ai/v1/systemone', (string) $transactions[0]['request']->getUri());
        self::assertSame('Bearer fixture-typesafe', $transactions[0]['request']->getHeaderLine('Authorization'));
        self::assertSame('jev-latest', Json::decodeObject((string) $transactions[0]['request']->getBody())['model']);
        self::assertSame('https://decisionapi.net/v1/systemone', (string) $transactions[1]['request']->getUri());
        self::assertSame('Bearer fixture-decisions', $transactions[1]['request']->getHeaderLine('Authorization'));
        self::assertSame('~typesafe/jev-latest', Json::decodeObject((string) $transactions[1]['request']->getBody())['model']);

        $this->expectException(\InvalidArgumentException::class);
        $decisions->ask('state', array_fill(0, 9, new Question('Is it valid?')));
    }

    public function testAuthenticatedHttpNeverFollowsRedirectsOrAcceptsAnInsecureEndpoint(): void
    {
        $transactions = [];
        $client = $this->mockClient([new Response(302, ['Location' => 'https://example.com/elsewhere'])], $transactions);
        $model = new HttpDecisionModel('https://test.example/v1/systemone', headers: ['Authorization' => 'Bearer fixture'], client: $client);
        try {
            $model->ask('state', ['x' => new Question('OK?')]);
            self::fail('Expected a rejected redirect.');
        } catch (ModelException $error) {
            self::assertStringContainsString('redirected', $error->getMessage());
            self::assertCount(1, $transactions);
        }
        $this->expectException(\InvalidArgumentException::class);
        new HttpDecisionModel('http://test.example/v1/systemone', headers: ['Authorization' => 'Bearer fixture'], client: $client);
    }

    public function testHttpProviderRejectsBinaryInputBeforeRequestingDecisions(): void
    {
        $transactions = [];
        $model = new HttpDecisionModel('http://127.0.0.1:9000/decide', client: $this->mockClient([], $transactions));
        try {
            $model->ask([new ImageBlock('png', ['bytes' => 'image-data'])], ['x' => new Question('OK?')]);
            self::fail('Expected a rejected binary input.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('binary', $error->getMessage());
            self::assertSame([], $transactions);
        }
    }

    /** @param class-string<\Throwable> $exception */
    #[DataProvider('responses')]
    public function testHttpProviderRejectsMalformedAnswersAndClassifiesServiceErrors(int $status, string $body, string $exception): void
    {
        $transactions = [];
        $model = new HttpDecisionModel('https://example.com/decision', client: $this->mockClient([new Response($status, [], $body)], $transactions));
        $this->expectException($exception);
        $model->ask('state', ['x' => new Question('Which?', ['a', 'b'])]);
    }

    /** @return iterable<array{int, string, class-string<\Throwable>}> */
    public static function responses(): iterable
    {
        yield [429, '{"message":"busy"}', ModelThrottledError::class];
        yield [413, 'too large', ContextWindowOverflowError::class];
        yield [424, '{"OriginalStatusCode":413}', ContextWindowOverflowError::class];
        yield [200, '{"model":"m","answers":{"x":{"type":"choice","choice":"a","probabilities":{"a":0.2,"b":0.8},"confidence":0.9}}}', ModelException::class];
        yield [200, '{"model":"m","answers":[]}', ModelException::class];
    }

    public function testSageMakerSignsRuntimeInvocation(): void
    {
        $transactions = [];
        $client = $this->mockClient([new Response(200, [], '{"model":"resolved","answers":{"x":{"type":"noul","noul":0.99}}}')], $transactions);
        $model = new SageMakerDecisionModel('decider-1', 'us-west-2', 'fixture-key', 'fixture-secret', 'fixture-token', client: $client);
        self::assertSame('sagemaker', $model->ask('state', ['x' => new Question('OK?')])->metadata->providerName);
        $request = $transactions[0]['request'];
        self::assertSame('https://runtime.sagemaker.us-west-2.amazonaws.com/endpoints/decider-1/invocations', (string) $request->getUri());
        self::assertSame('fixture-token', $request->getHeaderLine('X-Amz-Security-Token'));
        self::assertStringContainsString('/us-west-2/sagemaker/aws4_request', $request->getHeaderLine('Authorization'));
        self::assertSame(hash('sha256', (string) $request->getBody()), $request->getHeaderLine('X-Amz-Content-Sha256'));
    }

    public function testSignatureMatchesBotocoreWithEncodedPathAndRepeatedQueryParameters(): void
    {
        $request = new Request('POST', 'https://decider.example:8443/a%20b?x=2&kind=x+y&x=1', ['Content-Type' => 'application/json'], '{}');
        $signer = new AwsSignatureV4('lambda', 'us-west-2', 'fixture-key', 'fixture-secret', 'fixture-session');
        $signed = $signer->sign($request, new \DateTimeImmutable('2026-11-27T18:30:00Z'));
        self::assertSame('kind=x%20y&x=1&x=2', $signed->getUri()->getQuery());
        self::assertStringEndsWith('Signature=6e2661cda9ab01743caf8cb6af44c8fd63af9b034a2870fd2aab4742a48f49f1', $signed->getHeaderLine('Authorization'));
    }

    public function testDecisionBackedRouterSharesUsageWithTheAgent(): void
    {
        $transactions = [];
        $client = $this->mockClient([new Response(200, [], '{"model":"classifier","answers":{"candidate":{"type":"choice","choice":"c1","probabilities":{"c0":0.1,"c1":0.9},"confidence":0.95}},"usage":{"input_tokens":30,"output_tokens":2}}')], $transactions);
        $router = new ModelRouter([
            new RoutingCandidate(new AgenticScriptedModel([Events::text('small')]), 'small'),
            new RoutingCandidate(new AgenticScriptedModel([Events::text('large')]), 'large'),
        ], new ClassifierStrategy(new HttpDecisionModel('https://example.com/decision', client: $client)));
        $agent = new Agent(new AgentConfig($router, systemPrompt: 'Respond in English.'));
        $result = $agent->invoke('Compare the proposals.');

        self::assertSame('large', $result->text());
        self::assertNotNull($result->invocationContext);
        self::assertSame(37, $result->invocationContext->usage()->totalTokens());
        self::assertSame(1, $result->invocationContext->turnsTaken());
        self::assertSame('classifier', $result->invocationContext->usageByModel()[0]->modelId);
        $request = Json::decodeObject((string) $transactions[0]['request']->getBody());
        self::assertIsString($request['state']);
        self::assertSame('Compare the proposals.', Json::decodeObject($request['state'])['latestRequest']);
        self::assertSame(['c0' => null, 'c1' => null], $request['questions']['candidate']['criteria']);
    }

    /**
     * @param list<Response> $responses
     * @param list<array{request: RequestInterface}> $transactions
     */
    private function mockClient(array $responses, array &$transactions): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));

        return new Client(['handler' => $stack, 'on_stats' => static function (TransferStats $stats) use (&$transactions): void {
            $transactions[] = ['request' => $stats->getRequest()];
        }]);
    }
}
