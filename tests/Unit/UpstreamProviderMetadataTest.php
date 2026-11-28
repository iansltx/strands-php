<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use PHPUnit\Framework\TestCase;
use Strands\Models\BedrockModel;
use Strands\Models\LiteLLMModel;
use Strands\Models\ModelMetadata;
use Strands\Models\OpenAIModel;

final class UpstreamProviderMetadataTest extends TestCase
{
    public function testPublishedModelLimitsAndNestedPrefixesResolve(): void
    {
        self::assertSame(1_000_000, ModelMetadata::contextWindowLimit('global.us.anthropic.claude-opus-5-5'));
        self::assertSame(1_050_000, ModelMetadata::contextWindowLimit('gpt-5.6-sol'));
        self::assertSame(300_000, ModelMetadata::contextWindowLimit('amazon.nova-pro-v1:0'));
        self::assertNull(ModelMetadata::contextWindowLimit('unknown'));
        $model = new OpenAIModel('key', 'gpt-5.6-sol', new Client(['handler' => new MockHandler()]));
        self::assertSame(1_050_000, $model->contextWindowLimit());
        self::assertSame(0.5, $model->estimateUtilization(525_000));
    }

    public function testExplicitLimitsOverrideMetadataAndUpdatesTakeEffect(): void
    {
        $model = new OpenAIModel('key', additionalConfig: ['contextWindowLimit' => 100]);
        self::assertSame(100, $model->contextWindowLimit());
        self::assertSame(1.5, $model->estimateUtilization(150));
        $model->updateConfig(['contextWindowLimit' => null]);
        self::assertNull($model->contextWindowLimit());
        self::assertSame(0.5, $model->estimateUtilization(100_000));
        $snake = new OpenAIModel('key', additionalConfig: ['context_window_limit' => 400]);
        self::assertSame(400, $snake->contextWindowLimit());
    }

    public function testUnknownDeploymentsHaveNoAssumedContextLimit(): void
    {
        $model = new LiteLLMModel('gpt-4o');
        self::assertSame(128_000, $model->contextWindowLimit());
        $model->updateConfig(['modelId' => 'private-deployment']);
        self::assertNull($model->contextWindowLimit());
        self::assertSame(1.0, $model->estimateUtilization(200_000));
        $bedrock = new BedrockModel('us.eu.anthropic.claude-sonnet-5-5', accessKeyId: 'key', secretAccessKey: 'secret');
        self::assertSame(1_000_000, $bedrock->contextWindowLimit());
    }

    public function testNegativeTokenCountIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new LiteLLMModel('custom'))->estimateUtilization(-1);
    }
}
