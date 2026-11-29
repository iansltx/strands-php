<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Strands\Memory\AwsHttpClient;
use Strands\Messages\Message;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockInvokeModelConfig;
use Strands\Models\BedrockMantle;
use Strands\Models\BedrockMantleConfig;
use Strands\Models\BedrockModel;
use Strands\Models\SageMakerModel;
use Strands\Session\S3SessionManager;
use Strands\Storage\S3Storage;
use Strands\VendedMemoryStores\BedrockKnowledgeBaseConfig;
use Strands\VendedMemoryStores\BedrockKnowledgeBaseStore;
use Strands\VendedPlugins\S3OffloadedContentStore;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CurrentAwsCredentialChainTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/strands-aws-profile-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $credentials = $this->directory . '/credentials';
        $config = $this->directory . '/config';
        file_put_contents($credentials, "[strands-test]\naws_access_key_id = profile-key\naws_secret_access_key = test-secret\naws_session_token = profile-session\n");
        file_put_contents($config, "[profile strands-test]\nregion = eu-west-2\n");
        $variables = [
            'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN', 'AWS_BEARER_TOKEN_BEDROCK',
            'AWS_REGION', 'AWS_DEFAULT_REGION', 'AWS_ROLE_ARN', 'AWS_WEB_IDENTITY_TOKEN_FILE',
            'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI', 'AWS_CONTAINER_CREDENTIALS_FULL_URI',
            'AWS_ENDPOINT_URL', 'AWS_ENDPOINT_URL_BEDROCK_RUNTIME', 'AWS_ENDPOINT_URL_BEDROCK_AGENT',
            'AWS_ENDPOINT_URL_BEDROCK_AGENT_RUNTIME',
        ];
        foreach ($variables as $variable) {
            putenv($variable);
        }
        putenv('AWS_PROFILE=strands-test');
        putenv('AWS_CONFIG_FILE=' . $config);
        putenv('AWS_SHARED_CREDENTIALS_FILE=' . $credentials);
        putenv('AWS_EC2_METADATA_DISABLED=true');
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/credentials');
        unlink($this->directory . '/config');
        rmdir($this->directory);
    }

    public function testProfileCredentialsSignNormalBedrockSageMakerAndMemoryRequests(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"output":{"message":{"role":"assistant","content":[{"text":"converse"}]}},"stopReason":"end_turn"}'),
            new Response(200, [], '{"content":[{"type":"text","text":"invoke"}],"stop_reason":"end_turn"}'),
            new Response(200, [], '{"generated_text":"sagemaker"}'),
            new Response(200, [], '{"results":[]}'),
        ]));
        $stack->push(Middleware::history($history));
        $endpoint = 'https://aws.example.test:9443';
        $client = new Client(['handler' => $stack, 'base_uri' => $endpoint]);
        $converse = new BedrockModel(client: $client, additionalConfig: ['streaming' => false]);
        $claude = new AnthropicModel(client: $client, bedrock: new BedrockInvokeModelConfig(endpoint: $endpoint));
        $sagemaker = new SageMakerModel('test-endpoint', client: $client, additionalConfig: ['streaming' => false]);
        foreach ([[$converse, 'converse'], [$claude, 'invoke'], [$sagemaker, 'sagemaker']] as [$model, $text]) {
            $stream = $model->streamAggregated([Message::user('hello')]);
            iterator_to_array($stream, false);
            self::assertSame($text, $stream->getReturn()->message->text());
        }
        $memory = new AwsHttpClient($client);
        self::assertSame('eu-west-2', $memory->region());
        self::assertSame(['results' => []], $memory->json($endpoint, 'GET', '/knowledgebases'));

        foreach (['bedrock', 'bedrock', 'sagemaker', 'bedrock'] as $index => $service) {
            $request = $history[$index]['request'];
            self::assertInstanceOf(RequestInterface::class, $request);
            self::assertSame('aws.example.test:9443', $request->getHeaderLine('host'));
            self::assertStringContainsString('Credential=profile-key/', $request->getHeaderLine('authorization'));
            self::assertStringContainsString('/eu-west-2/' . $service . '/aws4_request', $request->getHeaderLine('authorization'));
            self::assertSame('profile-session', $request->getHeaderLine('x-amz-security-token'));
        }

        $now = new \DateTimeImmutable('2026-11-28T12:00:00Z');
        self::assertSame(
            BedrockMantle::mint('profile-key', 'test-secret', 'eu-west-2', 'profile-session', now: $now),
            BedrockMantle::bearerToken(new BedrockMantleConfig(), $now),
        );
    }

    public function testRegionalAwsRoutesFollowThePartitionForModelsAndStorage(): void
    {
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, [], '{}'),
            new Response(200, [], '{"content":[{"type":"text","text":"ok"}],"stop_reason":"end_turn"}'),
            new Response(200, [], '{"generated_text":"ok"}'),
            new Response(200),
        ]));
        $handler->push(Middleware::history($history));
        $client = new Client(['handler' => $handler]);
        $region = 'cn-northwest-1';
        $models = [
            new BedrockModel(region: $region, client: $client, additionalConfig: ['streaming' => false]),
            new AnthropicModel(client: $client, bedrock: new BedrockInvokeModelConfig(region: $region)),
            new SageMakerModel('test-endpoint', region: $region, client: $client, additionalConfig: ['streaming' => false]),
        ];
        foreach ($models as $model) {
            iterator_to_array($model->stream([Message::user('hello')]), false);
        }
        (new S3Storage('storage', region: $region, client: $client))->write('entry', 'content');

        foreach (['bedrock-runtime', 'bedrock-runtime', 'runtime.sagemaker', 's3'] as $index => $service) {
            $request = $history[$index]['request'];
            self::assertInstanceOf(RequestInterface::class, $request);
            self::assertSame($service . '.' . $region . '.amazonaws.com.cn', $request->getHeaderLine('host'));
            self::assertStringContainsString('/' . $region . '/', $request->getHeaderLine('authorization'));
        }
    }

    public function testBedrockMemoryUsesPartitionEndpointsAndPathStyleForADottedBucket(): void
    {
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"retrievalResults":[]}'), new Response(200), new Response(200, [], '{}'),
        ]));
        $handler->push(Middleware::history($history));
        $client = new AwsHttpClient(new Client(['handler' => $handler]), region: 'cn-northwest-1');
        $config = new BedrockKnowledgeBaseConfig(
            'knowledge',
            $client,
            knowledgeBaseType: 'VECTOR',
            dataSourceType: 'S3',
            dataSourceId: 'data',
            s3Bucket: 'dotted.bucket',
        );
        $store = new BedrockKnowledgeBaseStore('memory', $config, writable: true);

        self::assertSame([], $store->search('hello'));
        $store->add('new memory');

        self::assertIsArray($history);
        self::assertCount(3, $history);
        self::assertSame('bedrock-agent-runtime.cn-northwest-1.amazonaws.com.cn', $history[0]['request']->getUri()->getHost());
        self::assertSame('s3.cn-northwest-1.amazonaws.com.cn', $history[1]['request']->getUri()->getHost());
        self::assertStringStartsWith('/dotted.bucket/memories/', $history[1]['request']->getUri()->getPath());
        self::assertSame('bedrock-agent.cn-northwest-1.amazonaws.com.cn', $history[2]['request']->getUri()->getHost());
    }

    public function testExplicitAwsCredentialsWinOverEnvironmentAndProfile(): void
    {
        putenv('AWS_ACCESS_KEY_ID=environment-key');
        putenv('AWS_SECRET_ACCESS_KEY=environment-secret');
        putenv('AWS_SESSION_TOKEN=environment-session');
        putenv('AWS_REGION=us-west-1');
        putenv('AWS_BEARER_TOKEN_BEDROCK=environment-bearer');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{}')]));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'base_uri' => 'https://aws.example.test']);
        $model = new BedrockModel(
            region: 'us-east-2',
            accessKeyId: 'constructor-key',
            secretAccessKey: 'constructor-secret',
            sessionToken: 'constructor-session',
            client: $client,
            additionalConfig: ['streaming' => false],
        );
        iterator_to_array($model->stream([Message::user('hello')]), false);

        $request = $history[0]['request'];
        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertStringContainsString('Credential=constructor-key/', $request->getHeaderLine('authorization'));
        self::assertStringContainsString('/us-east-2/bedrock/aws4_request', $request->getHeaderLine('authorization'));
        self::assertSame('constructor-session', $request->getHeaderLine('x-amz-security-token'));
    }

    public function testProfileCredentialsSignScopedS3SessionOffloadAndDerivedAwsRequests(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(201), new Response(200, [], 'saved entry'), new Response(200, [], '{}'), new Response(404), new Response(200),
        ]));
        $stack->push(Middleware::history($history));
        $endpoint = 'https://aws.example.test';
        $client = new Client(['handler' => $stack, 'base_uri' => $endpoint]);

        $storage = new S3Storage('storage', client: $client, endpoint: $endpoint);
        self::assertSame('eu-west-2', $storage->region());
        $scoped = $storage->namespace('group');
        $scoped->write('entry', 'saved entry');
        self::assertSame('saved entry', $scoped->read('entry'));
        self::assertSame([], $storage->awsClient()->json($endpoint, 'GET', '/data'));
        $sessions = new S3SessionManager('sessions', client: $client, endpoint: $endpoint);
        self::assertNull($sessions->readSession('absent'));
        $archive = new S3OffloadedContentStore('offload', client: $client, endpoint: $endpoint, referenceGenerator: static fn (): string => 'record');
        self::assertSame('s3://offload/record.json', $archive->put('success', [['text' => 'content']]));

        foreach (['s3', 's3', 'bedrock', 's3', 's3'] as $index => $service) {
            $request = $history[$index]['request'];
            self::assertInstanceOf(RequestInterface::class, $request);
            self::assertStringContainsString('Credential=profile-key/', $request->getHeaderLine('authorization'));
            self::assertStringContainsString('/eu-west-2/' . $service . '/aws4_request', $request->getHeaderLine('authorization'));
            self::assertSame('profile-session', $request->getHeaderLine('x-amz-security-token'));
        }
    }
}
