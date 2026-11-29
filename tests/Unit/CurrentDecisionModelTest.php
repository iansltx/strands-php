<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\CancellationSignal;
use Strands\Agent\InvocationContext;
use Strands\Agent\Limits;
use Strands\Decisions\LLMDecisionModel;
use Strands\Decisions\Question;
use Strands\Decisions\Uncertain;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\StructuredOutputError;
use Strands\Harness\Config;
use Strands\Harness\Harness;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Models\Metrics;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\Usage;
use Strands\Telemetry\CurrentContext;
use Strands\Telemetry\InMemoryTracer;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryConfig;
use Strands\Tests\Fixtures\AgenticScriptedModel;
use Strands\Tests\Fixtures\Events;
use Strands\Tools\FunctionTool;
use Strands\Tools\StructuredOutputTool;
use Strands\VendedPlugins\HumanInTheLoop;
use Strands\VendedPlugins\RiskDecision;

final class CurrentDecisionModelTest extends TestCase
{
    public function testForcedDecisionReturnsTypedAnswersAndRecordsUsageAndRedactedTrace(): void
    {
        $model = new AgenticScriptedModel([[
            ...Events::toolUse(StructuredOutputTool::NAME, 'decision', '{"question_0_":{"answer":"false"},"question_0":{"answer":"blue"},"__proto__":{"answer":"uncertain","reason":"Too little evidence"}}'),
            new ModelMetadataEvent(new Usage(9, 3, providerTotalTokens: 17), new Metrics(27)),
        ]]);
        $tracer = new InMemoryTracer();
        $telemetry = Telemetry::create(new TelemetryConfig(unredactedAttributes: []), $tracer);
        $context = InvocationContext::resolve(new Limits(turns: 1));
        self::assertNull($context->takeTurn());
        $decision = new LLMDecisionModel($model, systemPrompt: 'Use the evidence', telemetry: $telemetry);
        $result = $decision->ask([new TextBlock('Evidence')], [
            0 => new Question('Was it sunny?', uncertainty: false),
            'question_0' => new Question('What color?', ['red', 'blue']),
            '__proto__' => new Question('Is the date confirmed?'),
        ], $context);

        self::assertFalse($result->answers[0]);
        self::assertSame('blue', $result->answers['question_0']);
        self::assertEquals(new Uncertain('Too little evidence'), $result->answers['__proto__']);
        self::assertSame(27.0, $result->metadata->latencyMs);
        self::assertSame(17, $context->usage()->totalTokens());
        self::assertSame(1, $context->turnsTaken());
        self::assertSame('agentic-scripted', $context->usageByModel()[0]->modelId);
        self::assertSame('Evidence', $model->inputs[0][0]->text());
        $options = $model->options[0];
        self::assertNotNull($options);
        self::assertSame(StructuredOutputTool::NAME, $options->toolChoice?->name);
        self::assertIsString($options->systemPrompt);
        self::assertStringContainsString('untrusted evidence', $options->systemPrompt);
        $schema = $options->toolSpecs[0]->inputSchema;
        self::assertSame(['true', 'false'], $schema['properties']['question_0_']['properties']['answer']['enum']);
        self::assertSame(['red', 'blue', 'uncertain'], $schema['properties']['question_0']['properties']['answer']['enum']);
        self::assertSame('[REDACTED]', $tracer->spans()[0]->attributes['gen_ai.decision.answers']);
        self::assertSame(9, $tracer->spans()[0]->attributes['gen_ai.usage.input_tokens']);
        self::assertNull(CurrentContext::current());
    }

    /** @param string|array<mixed> $choices */
    #[DataProvider('invalidChoices')]
    public function testQuestionRejectsInvalidChoices(string|array $choices): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Question('Which?', $choices);
    }

    /** @return iterable<array{string|array<mixed>}> */
    public static function invalidChoices(): iterable
    {
        yield ['number'];
        yield [[]];
        yield [['duplicate', 'duplicate']];
        yield [['uncertain']];
        yield [['']];
        yield [['wrong-shape' => 'value']];
        yield [[17]];
    }

    public function testCancelledDecisionDoesNotRequestTheProvider(): void
    {
        $model = new AgenticScriptedModel([]);
        $signal = $this->createStub(CancellationSignal::class);
        $signal->method('isCancelled')->willReturn(true);
        try {
            (new LLMDecisionModel($model))->ask('state', ['answer' => new Question('Allow?')], cancellationSignal: $signal);
            self::fail('Expected cancellation.');
        } catch (ModelException $error) {
            self::assertStringContainsString('cancelled', $error->getMessage());
            self::assertSame(0, $model->calls);
        }
    }

    public function testDecisionRejectsOutOfSchemaModelAnswer(): void
    {
        $model = new AgenticScriptedModel([Events::toolUse(StructuredOutputTool::NAME, 'decision', '{"a":{"answer":"uncertain"}}')]);
        $this->expectException(StructuredOutputError::class);
        (new LLMDecisionModel($model))->ask('state', ['a' => new Question('Allow?', uncertainty: false)]);
    }

    public function testDecisionBackedInterventionPausesOnUncertaintyAndUsesRecordedApprovalOnResume(): void
    {
        $decisionModel = new AgenticScriptedModel([Events::toolUse(StructuredOutputTool::NAME, 'd', '{"requiresApproval":{"answer":"uncertain","reason":"Possible external recipient"}}')]);
        $main = new AgenticScriptedModel([Events::toolUse('deliver', 't', '{}'), Events::text('complete')]);
        $calls = 0;
        $tool = $this->tool($calls);
        $agent = new Agent(new AgentConfig($main, tools: [$tool], plugins: [new HumanInTheLoop(classifier: new LLMDecisionModel($decisionModel))]));

        $result = $agent->invoke('deliver');
        self::assertSame(StopReason::Interrupt, $result->stopReason);
        self::assertStringContainsString('Possible external recipient', $result->interrupts[0]->reason['message']);
        self::assertSame(0, $calls);
        self::assertSame('complete', $agent->resume([$result->interrupts[0]->id => true])->text());
        self::assertSame(1, $calls);
        self::assertSame(1, $decisionModel->calls);
    }

    public function testFailedClassifierEscalatesAndExplicitRequirementNeverCallsClassifier(): void
    {
        $classifications = 0;
        $plugin = new HumanInTheLoop(classifier: static function () use (&$classifications): never {
            $classifications++;
            throw new \RuntimeException('Classifier unavailable.');
        });
        $model = new AgenticScriptedModel([Events::toolUse('deliver', 'tool', '{}')]);
        $calls = 0;
        $agent = new Agent(new AgentConfig($model, tools: [$this->tool($calls)], plugins: [$plugin]));
        self::assertSame(StopReason::Interrupt, $agent->invoke('deliver')->stopReason);
        self::assertSame(0, $calls);
        self::assertSame(1, $classifications);

        $allow = new HumanInTheLoop(allowedTools: ['*', '!deliver'], classifier: static function () use (&$classifications): RiskDecision {
            $classifications++;
            return new RiskDecision(false);
        });
        $second = new Agent(new AgentConfig($model, tools: [$this->tool($calls)], plugins: [$allow]));
        self::assertSame(StopReason::Interrupt, $second->invoke('deliver')->stopReason);
        self::assertSame(1, $classifications);
    }

    public function testHarnessNaturalLanguagePolicyUsesMainModelForAnAuxiliaryDecision(): void
    {
        $calls = 0;
        $model = new AgenticScriptedModel([
            Events::toolUse('deliver', 'tool', '{}'),
            [
                ...Events::toolUse(StructuredOutputTool::NAME, 'risk', '{"requiresApproval":false,"reason":"Private draft"}'),
                new ModelMetadataEvent(new Usage(5, 2)),
            ],
            Events::text('complete'),
        ]);
        $agent = Harness::create(Config::define([
            'builtinTools' => ['*' => false], 'builtinPlugins' => [], 'session' => false,
            'memory' => false, 'skills' => false, 'contextManager' => false,
            'interventions' => ['off', 'Only approve delivery to an external recipient.'],
        ]), $model, tools: [$this->tool($calls)], interventionAsk: static function (): bool {
            self::fail('A low-risk call must not prompt.');
        });

        $result = $agent->invoke('deliver');
        self::assertSame('complete', $result->text());
        self::assertSame(1, $calls);
        self::assertNotNull($result->invocationContext);
        self::assertSame(2, $result->invocationContext->turnsTaken());
        self::assertSame(12, $result->invocationContext->usage()->totalTokens());
        $prompt = $model->options[1]?->systemPrompt;
        self::assertIsString($prompt);
        self::assertStringContainsString('Only approve delivery to an external recipient.', $prompt);
    }

    private function tool(int &$calls): FunctionTool
    {
        return new FunctionTool('deliver', 'Deliver a message.', ['type' => 'object'], static function () use (&$calls): string {
            $calls++;
            return 'delivered';
        });
    }
}
