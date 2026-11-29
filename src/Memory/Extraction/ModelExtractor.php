<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Models\Model;
use Strands\Models\StreamOptions;
use Strands\Support\Json;
use Strands\Telemetry\Telemetry;
use Strands\Telemetry\TelemetryUsage;

/**
 * Model-backed Extractor that distills messages into discrete facts.
 *
 * A ModelExtractor calls a language model with a fact-extraction system prompt
 * and parses the response into ExtractionResult entries. Backends that extract
 * server-side should omit the extractor entirely.
 */
final class ModelExtractor implements Extractor
{
    private const string OUTPUT_FORMAT = 'Return ONLY a JSON array of objects, each: {"content": string}. '
        . 'If there is nothing worth remembering, return [].';

    /**
     * Default instruction guiding the model to emit discrete, durable facts as a
     * JSON array.
     */
    public const string DEFAULT_SYSTEM_PROMPT =
        "You extract durable facts worth remembering across future conversations from a transcript.\n"
        . "\n"
        . 'Each entry is one discrete, '
        . 'self-contained fact (a preference, decision, or stable detail about the user or task). Do not '
        . "include transient chit-chat, questions, or anything already obvious.\n\n"
        . self::OUTPUT_FORMAT;

    private readonly string $systemPrompt;

    public function __construct(private readonly ?Model $model = null, ?string $systemPrompt = null)
    {
        $this->systemPrompt = $systemPrompt === null ? self::DEFAULT_SYSTEM_PROMPT : $systemPrompt . "\n\n" . self::OUTPUT_FORMAT;
    }

    public function extract(array $messages, ?ExtractorContext $context = null): array
    {
        $model = $this->model ?? $context?->defaultModel;
        if ($model === null) {
            throw new \InvalidArgumentException('ModelExtractor: no model configured and no default model available');
        }
        if ($messages === []) {
            return [];
        }

        // Present the transcript as a single user turn so the system prompt governs extraction.
        $transcript = implode("\n", array_map(self::renderMessage(...), $messages));
        $prompt = Message::user(new TextBlock("Extract facts from the following transcript:\n\n" . $transcript));

        $telemetry = Telemetry::current();
        $attributes = ['gen_ai.input.messages' => $telemetry->config->redact(
            'gen_ai.input.messages',
            Json::encode([$prompt->toArray()]),
        )];
        $attributes['gen_ai.system_instructions'] = $telemetry->config->redact(
            'gen_ai.system_instructions',
            $this->systemPrompt,
        );
        $modelId = $model->modelId();
        if ($modelId !== null) {
            $attributes['gen_ai.request.model'] = $modelId;
        }
        $span = $telemetry->config->enabled ? $telemetry->startSpan('model.stream', $attributes) : null;
        $scope = $span?->activate();

        try {
            $aggregated = $model->streamAggregated([$prompt], new StreamOptions(
                systemPrompt: $this->systemPrompt,
                invocationContext: $context?->invocationContext,
            ));
            foreach ($aggregated as $event) {
                // The aggregation itself accumulates the final assistant message.
            }
            $result = $aggregated->getReturn();
            if ($result->metadata?->usage !== null) {
                $usage = $result->metadata->usage;
                $context?->invocationContext?->recordUsage($usage, $model->providerName(), $model->modelId());
                if ($span !== null) {
                    TelemetryUsage::record($span, $usage);
                }
            }
        } catch (\Throwable $error) {
            $span?->recordException($error);
            throw $error;
        } finally {
            $scope?->detach();
            $span?->end();
        }

        $text = '';
        foreach ($result->message->content as $block) {
            if ($block instanceof TextBlock) {
                $text .= $block->text;
            }
        }

        return self::parseEntries(trim($text));
    }

    /**
     * Render one message as "role: text", joining its non-empty text blocks.
     */
    private static function renderMessage(Message $message): string
    {
        $parts = [];
        foreach ($message->content as $block) {
            if ($block instanceof TextBlock && $block->text !== '') {
                $parts[] = $block->text;
            }
        }

        return $message->role->value . ': ' . implode("\n", $parts);
    }

    /**
     * Extract the substring from the first "[" to the last "]", or null if absent.
     */
    private static function extractJsonArray(string $text): ?string
    {
        $start = strpos($text, '[');
        $end = strrpos($text, ']');
        if ($start === false || $end === false || $end < $start) {
            return null;
        }

        return substr($text, $start, $end - $start + 1);
    }

    /**
     * Parse the model's response into entries.
     *
     * Tolerates the array being wrapped in prose or a code fence. Malformed
     * output yields no entries rather than throwing.
     *
     * @return list<ExtractionResult>
     */
    private static function parseEntries(string $text): array
    {
        $jsonText = self::extractJsonArray($text);
        if ($jsonText === null) {
            return [];
        }

        try {
            $parsed = json_decode($jsonText, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!is_array($parsed) || !array_is_list($parsed)) {
            return [];
        }

        $entries = [];
        foreach ($parsed as $item) {
            if (!is_array($item) || !is_string($item['content'] ?? null)) {
                continue;
            }
            $content = trim($item['content']);
            if ($content === '') {
                continue;
            }
            $rawMetadata = $item['metadata'] ?? null;
            $metadata = null;
            if (is_array($rawMetadata)) {
                /** @var array<string, mixed> $rawMetadata */
                $metadata = $rawMetadata;
            }
            $entries[] = new ExtractionResult($content, $metadata);
        }

        return $entries;
    }
}
