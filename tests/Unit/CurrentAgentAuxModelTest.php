<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\ContextManager\ContextState;
use Strands\ContextManager\Offload;
use Strands\ContextManager\OffloadTarget;
use Strands\ContextManager\SummarizeConfig;
use Strands\Memory\Extraction\ExtractionConfig;
use Strands\Memory\Extraction\Extractor;
use Strands\Memory\Extraction\InvocationTrigger;
use Strands\Memory\Extraction\ModelExtractor;
use Strands\Memory\MemoryManager;
use Strands\Memory\MemoryStoreConfig;
use Strands\Messages\Message;
use Strands\Models\BedrockModel;
use Strands\Models\Model;
use Strands\Models\Routing\ModelRouter;
use Strands\Models\StreamOptions;
use Strands\Plugins\ModelDecorator;
use Strands\Plugins\Plugin;
use Strands\Tests\Fixtures\Events;
use Strands\Tests\Fixtures\JudgeScriptedModel;
use Strands\Tests\Fixtures\ScriptedModel;
use Strands\Tests\Fixtures\TokenCountingModel;
use Strands\Tests\Fixtures\UpstreamAddStore;
use Strands\Tests\Fixtures\UpstreamExtractionStub;
use Strands\VendedPlugins\GoalJudge;
use Strands\VendedTools\WebFetch;

final class CurrentAgentAuxModelTest extends TestCase
{
    public function testUnsetAuxiliaryModelFollowsTheCurrentMainModel(): void
    {
        $first = new ScriptedModel([Events::text('first')]);
        $second = new ScriptedModel([Events::text('second')]);
        $agent = new Agent(new AgentConfig($first));
        self::assertSame($first, $agent->auxModel());

        $agent->setModel($second);

        self::assertSame($second, $agent->model());
        self::assertSame($second, $agent->auxModel());
        self::assertSame('second', $agent->invoke('question')->text());
        self::assertSame(0, $first->calls);
        self::assertSame(1, $second->calls);
    }

    public function testExplicitAuxiliaryModelIsIndependentOfTheMainLoopAndCanBeReverted(): void
    {
        $main = new ScriptedModel([Events::text('main')]);
        $aux = new ScriptedModel([Events::text('aux')]);
        $otherMain = new ScriptedModel([Events::text('other main')]);
        $otherAux = new ScriptedModel([Events::text('other aux')]);
        $agent = new Agent(new AgentConfig($main, auxModel: $aux));
        self::assertSame($main, $agent->model());
        self::assertSame($aux, $agent->auxModel());
        self::assertSame('main', $agent->invoke('question')->text());
        self::assertSame(0, $aux->calls);

        $agent->setModel($otherMain);
        self::assertSame($aux, $agent->auxModel());
        $agent->setAuxModel($otherAux);
        self::assertSame($otherAux, $agent->auxModel());
        self::assertSame($otherMain, $agent->model());
        $agent->setAuxModel(null);
        self::assertSame($otherMain, $agent->auxModel());
        $agent->setModel($main);
        self::assertSame($main, $agent->auxModel());
    }

    public function testMainAndAuxiliaryStringsResolveToBedrockModelsWithoutInference(): void
    {
        $saved = [
            'AWS_BEARER_TOKEN_BEDROCK' => getenv('AWS_BEARER_TOKEN_BEDROCK'),
            'AWS_REGION' => getenv('AWS_REGION'),
        ];
        putenv('AWS_BEARER_TOKEN_BEDROCK=unit-test-token-not-a-credential');
        putenv('AWS_REGION=us-east-1');
        try {
            $agent = new Agent(new AgentConfig(
                'amazon.nova-lite-v1:0',
                auxModel: 'us.anthropic.claude-haiku-4-5-20251001-v1:0',
            ));
            self::assertInstanceOf(BedrockModel::class, $agent->model());
            self::assertSame('amazon.nova-lite-v1:0', $agent->model()->modelId());
            self::assertInstanceOf(BedrockModel::class, $agent->auxModel());
            self::assertSame('us.anthropic.claude-haiku-4-5-20251001-v1:0', $agent->auxModel()->modelId());

            $agent->setAuxModel('amazon.nova-micro-v1:0');
            self::assertInstanceOf(BedrockModel::class, $agent->auxModel());
            self::assertSame('amazon.nova-micro-v1:0', $agent->auxModel()->modelId());
            $agent->setModel('amazon.nova-pro-v1:0');
            self::assertSame('amazon.nova-pro-v1:0', $agent->model()->modelId());
            self::assertSame('amazon.nova-micro-v1:0', $agent->auxModel()->modelId());
            $agent->setAuxModel(null);
            self::assertSame($agent->model(), $agent->auxModel());
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    public function testMainModelReplacementKeepsPluginDecorationButExplicitAuxiliaryModelsStayUnwrapped(): void
    {
        $plugin = $this->createMock(Plugin::class);
        $plugin->method('name')->willReturn('test:decorator');
        $plugin->expects(self::exactly(2))->method('decorateModel')->willReturnCallback(
            static fn (Model $model): Model => new class ($model) extends ModelDecorator {
                public function stream(array $messages, ?StreamOptions $options = null): iterable
                {
                    return $this->inner->stream($messages, $options);
                }
            },
        );
        $first = new ScriptedModel([]);
        $second = new ScriptedModel([]);
        $agent = new Agent(new AgentConfig($first, plugins: [$plugin]));
        $decorated = $agent->model();
        self::assertInstanceOf(ModelDecorator::class, $decorated);
        self::assertSame($first, $decorated->innerModel());
        self::assertSame($decorated, $agent->auxModel());

        $agent->setModel($second);
        $replacement = $agent->model();
        self::assertInstanceOf(ModelDecorator::class, $replacement);
        self::assertSame($second, $replacement->innerModel());
        self::assertSame($replacement, $agent->auxModel());
        $agent->setAuxModel($first);
        self::assertSame($first, $agent->auxModel());
    }

    #[DataProvider('routerAssignmentCases')]
    public function testAuxiliaryModelRejectsRoutersAtConstructionAndAssignment(bool $setter): void
    {
        $main = new ScriptedModel([]);
        $router = new ModelRouter([new ScriptedModel([])]);
        if (!$setter) {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('not a ModelRouter');
            new Agent(new AgentConfig($main, auxModel: $router));
            return;
        }

        $aux = new ScriptedModel([]);
        $agent = new Agent(new AgentConfig($main, auxModel: $aux));
        try {
            $agent->setAuxModel($router);
            self::fail('A ModelRouter cannot be an auxiliary model.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('not a ModelRouter', $error->getMessage());
        }
        self::assertSame($aux, $agent->auxModel(), 'Rejected reassignment leaves the previous model intact.');
        self::assertSame($main, $agent->model());
    }

    /** @return iterable<string, array{bool}> */
    public static function routerAssignmentCases(): iterable
    {
        yield 'constructor' => [false];
        yield 'setter' => [true];
    }

    #[DataProvider('invalidAuxiliaryModels')]
    public function testAuxiliaryModelParametersRejectUnsupportedTypes(mixed $invalid): void
    {
        $main = new ScriptedModel([]);
        $agent = new Agent(new AgentConfig($main));
        try {
            new Agent(new AgentConfig($main, auxModel: $invalid));
            self::fail('Invalid auxiliary model configuration must fail.');
        } catch (\TypeError $error) {
            self::assertStringContainsString('auxModel', $error->getMessage());
        }
        self::assertSame($main, $agent->auxModel());
        $this->expectException(\TypeError::class);
        $agent->setAuxModel($invalid);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidAuxiliaryModels(): iterable
    {
        yield 'integer' => [42];
        yield 'boolean' => [false];
        yield 'array' => [[]];
        yield 'unrelated object' => [new \stdClass()];
    }

    #[DataProvider('summarizationCases')]
    public function testSummarizationUsesExplicitThenMainModel(
        bool $configureAux,
        bool $configureExplicit,
        string $chosen,
        bool $messageLevel,
    ): void {
        $main = new TokenCountingModel(null, [Events::text('main summary')]);
        $aux = new TokenCountingModel(null, [Events::text('aux summary')]);
        $explicit = new TokenCountingModel(null, [Events::text('explicit summary')]);
        $agent = new Agent(new AgentConfig($main, auxModel: $configureAux ? $aux : null));
        $target = $messageLevel ? OffloadTarget::Any : OffloadTarget::AssistantText;
        $strategy = Offload::summarize($target, new SummarizeConfig(
            model: $configureExplicit ? $explicit : null,
        ));
        $strategy = $messageLevel ? $strategy->when(utilization: 0.7) : $strategy->when(threshold: 0);
        $context = self::summaryContext($agent);

        self::assertTrue($strategy->apply($context));

        self::assertStringContainsString($chosen . ' summary', $context->messages[1]->text());
        self::assertSame($chosen === 'main' ? 1 : 0, $main->calls);
        self::assertSame(0, $aux->calls);
        self::assertSame($chosen === 'explicit' ? 1 : 0, $explicit->calls);
    }

    /** @return iterable<string, array{bool, bool, string, bool}> */
    public static function summarizationCases(): iterable
    {
        foreach (self::precedenceCases() as $name => [$auxiliary, $explicit]) {
            $chosen = $explicit ? 'explicit' : 'main';
            yield $name . ' blocks' => [$auxiliary, $explicit, $chosen, false];
            yield $name . ' messages' => [$auxiliary, $explicit, $chosen, true];
        }
    }

    public function testSummarizationFollowsMainModelChangesAtCallTime(): void
    {
        $main = new TokenCountingModel(null, [Events::text('main')]);
        $aux = new TokenCountingModel(null, [Events::text('aux')]);
        $replacementAux = new TokenCountingModel(null, [Events::text('replacement aux')]);
        $replacementMain = new TokenCountingModel(null, [Events::text('replacement main')]);
        $agent = new Agent(new AgentConfig($main, auxModel: $aux));
        $strategy = Offload::summarize(OffloadTarget::AssistantText)->when(utilization: 0.7);
        foreach ([$aux, $replacementAux, null] as $model) {
            $agent->setAuxModel($model);
            $context = self::summaryContext($agent);
            self::assertTrue($strategy->apply($context));
            self::assertStringEndsWith("\n\nmain", $context->messages[1]->text());
        }
        self::assertSame(0, $aux->calls);
        self::assertSame(0, $replacementAux->calls);
        $agent->setModel($replacementMain);
        $context = self::summaryContext($agent);
        self::assertTrue($strategy->apply($context));
        self::assertStringEndsWith("\n\nreplacement main", $context->messages[1]->text());
    }

    #[DataProvider('precedenceCases')]
    public function testMemoryExtractionUsesExplicitThenAuxiliaryThenMainModel(
        bool $configureAux,
        bool $configureExplicit,
        string $chosen,
    ): void {
        $main = new ScriptedModel([Events::text('answer'), Events::text('[{"content":"main fact"}]')]);
        $aux = new ScriptedModel([Events::text('[{"content":"aux fact"}]')]);
        $explicit = new ScriptedModel([Events::text('[{"content":"explicit fact"}]')]);
        $store = self::extractionStore(new ModelExtractor($configureExplicit ? $explicit : null));
        $agent = new Agent(new AgentConfig(
            $main,
            memoryManager: new MemoryManager([$store], searchTool: false, injection: false),
            auxModel: $configureAux ? $aux : null,
        ));

        self::assertSame('answer', $agent->invoke('remember a fact')->text());

        self::assertSame([$chosen . ' fact'], $store->writes);
        self::assertSame($chosen === 'main' ? 2 : 1, $main->calls);
        self::assertSame($chosen === 'aux' ? 1 : 0, $aux->calls);
        self::assertSame($chosen === 'explicit' ? 1 : 0, $explicit->calls);
    }

    #[DataProvider('routerAssignmentCases')]
    public function testMemoryExtractionCapturesItsDefaultModelWhenAttached(bool $configuredAux): void
    {
        $main = new ScriptedModel([]);
        $aux = new ScriptedModel([]);
        $replacementMain = new ScriptedModel([Events::text('answer')]);
        $replacementAux = new ScriptedModel([]);
        $extractor = new UpstreamExtractionStub();
        $store = self::extractionStore($extractor);
        $agent = new Agent(new AgentConfig(
            $main,
            memoryManager: new MemoryManager([$store], searchTool: false, injection: false),
            auxModel: $configuredAux ? $aux : null,
        ));
        $agent->setModel($replacementMain);
        $agent->setAuxModel($replacementAux);

        $agent->invoke('remember');

        self::assertSame(1, $extractor->extractCalls);
        self::assertSame($configuredAux ? $aux : $main, $extractor->contexts[0]?->defaultModel);
        self::assertSame($replacementAux, $agent->auxModel());
    }

    #[DataProvider('precedenceCases')]
    public function testGoalJudgeUsesExplicitThenAuxiliaryThenMainModel(
        bool $configureAux,
        bool $configureExplicit,
        string $chosen,
    ): void {
        $main = new JudgeScriptedModel([['passed' => true, 'feedback' => 'main']]);
        $aux = new JudgeScriptedModel([['passed' => true, 'feedback' => 'aux']]);
        $explicit = new JudgeScriptedModel([['passed' => true, 'feedback' => 'explicit']]);
        $agent = new Agent(new AgentConfig(
            $main,
            messages: [Message::user('question'), Message::assistant('answer')],
            auxModel: $configureAux ? $aux : null,
        ));

        $outcome = GoalJudge::judge('Answer the question.', $agent, $configureExplicit ? $explicit : null);

        self::assertTrue($outcome->passed);
        self::assertSame($chosen, $outcome->feedback);
        self::assertSame($chosen === 'main' ? 1 : 0, $main->calls);
        self::assertSame($chosen === 'aux' ? 1 : 0, $aux->calls);
        self::assertSame($chosen === 'explicit' ? 1 : 0, $explicit->calls);
    }

    #[DataProvider('precedenceCases')]
    public function testWebFetchResolvesExplicitThenCurrentAuxiliaryThenMainModel(
        bool $configureAux,
        bool $configureExplicit,
        string $chosen,
    ): void {
        $main = new ScriptedModel([Events::text('main')]);
        $oldAux = new ScriptedModel([Events::text('stale auxiliary model')]);
        $aux = new ScriptedModel([Events::text('aux')]);
        $explicit = new ScriptedModel([Events::text('explicit')]);
        $tool = WebFetch::make(
            client: new Client(['handler' => new MockHandler([
                new Response(200, ['Content-Type' => 'text/plain'], 'page content'),
            ])]),
            model: $configureExplicit ? $explicit : null,
        );
        $agent = new Agent(new AgentConfig($main, tools: [$tool], auxModel: $configureAux ? $oldAux : null));
        if ($configureAux) {
            $agent->setAuxModel($aux);
        }

        $answer = $agent->callTool('web_fetch', ['url' => 'https://page.test/item', 'prompt' => 'What does it say?']);

        self::assertSame($chosen . "\n", $answer);
        self::assertSame($chosen === 'main' ? 1 : 0, $main->calls);
        self::assertSame($chosen === 'aux' ? 1 : 0, $aux->calls);
        self::assertSame($chosen === 'explicit' ? 1 : 0, $explicit->calls);
        self::assertSame(0, $oldAux->calls);
    }

    /** @return iterable<string, array{bool, bool, string}> */
    public static function precedenceCases(): iterable
    {
        yield 'main fallback' => [false, false, 'main'];
        yield 'auxiliary fallback' => [true, false, 'aux'];
        yield 'explicit over auxiliary' => [true, true, 'explicit'];
        yield 'explicit without auxiliary' => [false, true, 'explicit'];
    }

    private static function summaryContext(Agent $agent): ContextState
    {
        return new ContextState([
            Message::user('task'),
            Message::assistant('old response'),
            Message::user('latest request'),
        ], $agent, 0.9);
    }

    private static function extractionStore(Extractor $extractor): UpstreamAddStore
    {
        return new UpstreamAddStore(new MemoryStoreConfig(
            'facts',
            writable: true,
            extraction: new ExtractionConfig(trigger: new InvocationTrigger(), extractor: $extractor),
        ));
    }
}
