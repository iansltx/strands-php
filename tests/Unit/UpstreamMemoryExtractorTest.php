<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Memory\Extraction\ExtractionResult;
use Strands\Memory\Extraction\ExtractorContext;
use Strands\Memory\Extraction\ModelExtractor;
use Strands\Messages\Message;
use Strands\Models\StreamOptions;
use Strands\Tests\Fixtures\UpstreamExtractionRecordingModel;

/**
 * Behavior parity tests for ModelExtractor, ported from the upstream
 * ``tests/strands/memory/test_model_extractor.py`` suite. The extractor is
 * driven through its public extract() API with a scripted model, so the real
 * aggregate-and-parse path is exercised.
 */
final class UpstreamMemoryExtractorTest extends TestCase
{
    public function testParsesAJsonArrayOfEntriesFromTheModelResponse(): void
    {
        $model = new UpstreamExtractionRecordingModel([
            '[{"content": "User prefers dark mode"}, {"content": "Lives in Berlin"}]',
        ]);
        $extractor = new ModelExtractor($model);

        $entries = $extractor->extract([Message::user('I like dark mode and live in Berlin')]);

        self::assertEquals(
            [new ExtractionResult('User prefers dark mode'), new ExtractionResult('Lives in Berlin')],
            $entries,
        );
    }

    public function testExtractsAJsonArrayEvenWhenWrappedInProseOrACodeFence(): void
    {
        $model = new UpstreamExtractionRecordingModel([
            "Here are the facts:\n```json\n[{\"content\": \"fact\"}]\n```\nHope that helps.",
        ]);
        $extractor = new ModelExtractor($model);

        $entries = $extractor->extract([Message::user('something')]);

        self::assertEquals([new ExtractionResult('fact')], $entries);
    }

    public function testPreservesEntryMetadata(): void
    {
        $model = new UpstreamExtractionRecordingModel([
            '[{"content": "fact", "metadata": {"topic": "pref"}}]',
        ]);
        $extractor = new ModelExtractor($model);

        $entries = $extractor->extract([Message::user('x')]);

        self::assertEquals([new ExtractionResult('fact', ['topic' => 'pref'])], $entries);
    }

    public function testReturnsNoEntriesOnMalformedJsonWithoutThrowing(): void
    {
        $model = new UpstreamExtractionRecordingModel(['not json at all']);
        $extractor = new ModelExtractor($model);

        $entries = $extractor->extract([Message::user('x')]);

        self::assertSame([], $entries);
    }

    public function testDropsEntriesWithoutAStringContentAndEmptyStrings(): void
    {
        $model = new UpstreamExtractionRecordingModel([
            '[{"content": "keep"}, {"content": ""}, {"foo": "bar"}, "loose"]',
        ]);
        $extractor = new ModelExtractor($model);

        $entries = $extractor->extract([Message::user('x')]);

        self::assertEquals([new ExtractionResult('keep')], $entries);
    }

    public function testReturnsEmptyForAnEmptyMessageBatchWithoutCallingTheModel(): void
    {
        $model = new UpstreamExtractionRecordingModel(['ignored']);
        $extractor = new ModelExtractor($model);

        $entries = $extractor->extract([]);

        self::assertSame([], $entries);
        self::assertSame(0, $model->calls);
    }

    public function testFallsBackToTheDefaultModelFromContextWhenNoneConfigured(): void
    {
        $model = new UpstreamExtractionRecordingModel(['[{"content": "fact"}]']);
        $extractor = new ModelExtractor();

        $entries = $extractor->extract([Message::user('x')], new ExtractorContext($model));

        self::assertEquals([new ExtractionResult('fact')], $entries);
    }

    public function testRaisesWhenNoModelIsConfiguredAndNoDefaultIsProvided(): void
    {
        $extractor = new ModelExtractor();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('no model configured');
        $extractor->extract([Message::user('x')]);
    }

    public function testSendsTheTranscriptAsASingleUserTurnWithTheDefaultSystemPrompt(): void
    {
        $model = new UpstreamExtractionRecordingModel(['[{"content": "fact"}]']);
        $extractor = new ModelExtractor($model);

        $extractor->extract([
            Message::user('remember that I like dark mode'),
            Message::assistant('Noted, dark mode it is.'),
        ]);

        self::assertSame(1, $model->calls);
        self::assertCount(1, $model->inputs[0]);
        $prompt = $model->inputs[0][0];
        self::assertSame('user', $prompt->role->value);
        self::assertSame(
            "Extract facts from the following transcript:\n\n"
                . "user: remember that I like dark mode\n"
                . 'assistant: Noted, dark mode it is.',
            $prompt->text(),
        );
        self::assertSame(ModelExtractor::DEFAULT_SYSTEM_PROMPT, $model->options[0]?->systemPrompt);
    }

    public function testCustomSystemPromptSteersExtraction(): void
    {
        $model = new UpstreamExtractionRecordingModel(['[{"content": "fact"}]']);
        $extractor = new ModelExtractor($model, 'Extract user preferences.');

        $entries = $extractor->extract([Message::user('x')]);

        self::assertSame('fact', $entries[0]->content);
        self::assertSame(
            "Extract user preferences.\n\n" . 'Return ONLY a JSON array of objects, each: {"content": string}. '
                . 'If there is nothing worth remembering, return [].',
            $model->options[0]?->systemPrompt,
        );
    }

    public function testEmptyOnlyMessagesRenderEmptySegmentsIntoTheTranscript(): void
    {
        $model = new UpstreamExtractionRecordingModel(['[]']);
        $extractor = new ModelExtractor($model);

        $entries = $extractor->extract([Message::assistant('')]);

        self::assertSame([], $entries);
        self::assertSame(
            "Extract facts from the following transcript:\n\nassistant: ",
            $model->inputs[0][0]->text(),
        );
    }

    public function testExtractionOptionsStreamToTheModelWithSystemPrompt(): void
    {
        $model = new UpstreamExtractionRecordingModel(['[{"content": "fact"}]']);
        $extractor = new ModelExtractor($model);

        $extractor->extract([Message::user('x')]);

        $options = $model->options[0];
        self::assertInstanceOf(StreamOptions::class, $options);
        self::assertSame(ModelExtractor::DEFAULT_SYSTEM_PROMPT, $options->systemPrompt);
        self::assertSame([], $options->toolSpecs);
    }
}
