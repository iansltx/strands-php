<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Exceptions\ConfigurationException;
use Strands\Models\AnthropicModel;
use Strands\Models\BedrockModel;
use Strands\Models\GeminiModel;
use Strands\Models\OpenAIModel;
use Strands\Models\OpenAIResponsesModel;
use Strands\Session\RepositorySessionManager;
use Strands\Tests\Fixtures\InMemorySessionRepository;
use Strands\Tests\Fixtures\ScriptedModel;

final class CurrentAgentDefaultsTest extends TestCase
{
    public function testDefaultAgentAndBedrockUseTheCurrentGlobalModel(): void
    {
        $variable = 'AWS_BEARER_TOKEN_BEDROCK';
        $previous = getenv($variable);
        putenv($variable . '=fixture');
        try {
            $agent = new Agent();
            self::assertInstanceOf(BedrockModel::class, $agent->model());
            self::assertSame('global.anthropic.claude-sonnet-4-6', $agent->model()->modelId());
        } finally {
            putenv($previous === false ? $variable : $variable . '=' . $previous);
        }
        self::assertSame('global.anthropic.claude-sonnet-4-6', (new BedrockModel(apiKey: 'fixture'))->modelId());
    }

    public function testDirectModelsUseTheCurrentUpstreamDefaults(): void
    {
        self::assertSame('claude-sonnet-4-6', (new AnthropicModel(apiKey: 'fixture'))->modelId());
        self::assertSame('gpt-5.4', (new OpenAIModel(apiKey: 'fixture'))->modelId());
        self::assertSame('gpt-5.4', (new OpenAIResponsesModel(apiKey: 'fixture'))->modelId());
        self::assertSame('gemini-2.5-flash', (new GeminiModel(apiKey: 'fixture'))->modelId());
    }

    public function testRepositorySessionManagerRequiresSnapshotSupportForContextManagement(): void
    {
        $manager = new RepositorySessionManager(new InMemorySessionRepository());
        $model = new ScriptedModel([]);
        $agent = new Agent(new AgentConfig($model, contextManager: false, sessionManager: $manager));
        self::assertNull($agent->contextManager());

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('SnapshotSessionManager');
        new Agent(new AgentConfig($model, contextManager: 'auto', sessionManager: $manager));
    }
}
