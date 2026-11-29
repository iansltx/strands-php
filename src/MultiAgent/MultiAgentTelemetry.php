<?php

declare(strict_types=1);

namespace Strands\MultiAgent;

use Generator;
use Strands\Messages\ContentBlock;
use Strands\Support\Json;
use Strands\Telemetry\ContentParts;
use Strands\Telemetry\ContextualSpan;
use Strands\Telemetry\SpanCancellation;
use Strands\Telemetry\StrandsTelemetry;
use Strands\Telemetry\TelemetryConfig;

/** @internal */
final class MultiAgentTelemetry
{
    /**
     * @template TResult of MultiAgentRunResult
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input
     * @param array<string, bool|int|float|string|null> $attributes
     * @param Generator<int, object, mixed, TResult> $stream
     * @return Generator<int, object, mixed, TResult>
     */
    public static function stream(
        string $operation,
        string|ContentBlock|array $input,
        array $attributes,
        Generator $stream,
    ): Generator {
        $telemetry = StrandsTelemetry::telemetry();
        $config = $telemetry->config;
        if (!$config->enabled) {
            return yield from $stream;
        }

        $providerAttribute = $config->latestGenAiConventions ? 'gen_ai.provider.name' : 'gen_ai.system';
        $span = $telemetry->startSpan($operation, array_replace([
            'gen_ai.operation.name' => $operation,
            $providerAttribute => 'strands-agents',
        ], $attributes));
        $scope = $span->activate();
        try {
            self::recordInput($span, $config, $input);
            $result = yield from $stream;
            $span->end();

            return $result;
        } catch (\Throwable $error) {
            if (!$span->isEnded()) {
                $span->recordException($error);
                $span->end();
            }
            throw $error;
        } finally {
            $scope->detach();
            SpanCancellation::endWithCancellation($span, 'GeneratorClosed');
        }
    }

    /** @param string|ContentBlock|list<ContentBlock|array<string, mixed>> $input */
    private static function recordInput(ContextualSpan $span, TelemetryConfig $config, string|ContentBlock|array $input): void
    {
        $attribute = 'gen_ai.input.messages';
        $blocks = match (true) {
            is_string($input) => [['text' => $input]],
            $input instanceof ContentBlock => [$input->toArray()],
            default => array_map(static fn (ContentBlock|array $block): array => $block instanceof ContentBlock ? $block->toArray() : $block, $input),
        };
        if (!$config->latestGenAiConventions) {
            $content = is_string($input) ? $input : Json::encode($blocks);
            $span->addEvent('gen_ai.user.message', ['content' => $config->redact($attribute, $content)]);
            return;
        }

        $content = $config->redact($attribute, Json::encode([['role' => 'user', 'parts' => ContentParts::mapBlocks($blocks)]]));
        if ($config->spanAttributesOnly) {
            $span->setAttribute($attribute, $content);
        } else {
            $span->addEvent('gen_ai.client.inference.operation.details', [$attribute => $content]);
        }
    }
}
