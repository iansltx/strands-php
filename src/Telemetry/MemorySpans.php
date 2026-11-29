<?php

declare(strict_types=1);

namespace Strands\Telemetry;

use Strands\Memory\MemoryEntry;
use Strands\Support\Json;

/**
 * Lifecycle helpers for memory-operation spans.
 *
 * Mirrors the upstream strands-py Tracer memory span methods added in d9b90614
 * (start/end for memory.search, memory.add, memory.inject, memory.extract) so the
 * memory subsystem can emit upstream-shaped spans. PHP additionally preserves its
 * configured input/output content redaction policy. In
 * span-attributes-only mode, promotes each event's attributes onto the span under the
 * `content` key. PHP spans have no event channel, so the promoted form is always used.
 *
 * The optional `parent_span`/`force_root`/link parameters of the upstream signatures are
 * omitted: background extraction explicitly clears ambient context to start detached;
 * the scheduling agent
 * run is still recorded via `memory.parent.trace_id`/`memory.parent.span_id` attributes.
 */
final readonly class MemorySpans
{
    public function __construct(private readonly Telemetry $telemetry)
    {
    }

    /**
     * @param list<string> $storeNames
     * @param array<string, bool|int|float|string|null> $customTraceAttributes
     */
    public function startMemorySearchSpan(
        string $query,
        array $storeNames,
        ?int $maxSearchResults = null,
        array $customTraceAttributes = [],
    ): Span {
        $attributes = $this->attributes('memory.search');
        $attributes['memory.store.names'] = Json::encode(array_values($storeNames));
        $attributes['memory.store.count'] = count($storeNames);
        if ($maxSearchResults !== null) {
            $attributes['memory.max_search_results'] = $maxSearchResults;
        }
        $attributes = array_replace($attributes, $customTraceAttributes);

        $span = $this->telemetry->startSpan('memory.search', $attributes);
        $span->setAttribute('content', $this->telemetry->config->redact('gen_ai.input.messages', $query));

        return $span;
    }

    /**
     * @param list<MemoryEntry>|list<array{content: mixed, store_name?: ?string, metadata?: ?array<string, mixed>}>|null $entries
     */
    public function endMemorySearchSpan(
        ?Span $span,
        ?array $entries = null,
        int $storeFailureCount = 0,
        ?\Throwable $error = null,
    ): void {
        if ($span === null || $span->isEnded()) {
            return;
        }

        $rows = [];
        foreach ($entries ?? [] as $entry) {
            $rows[] = self::entryRow($entry);
        }

        $span->setAttribute('memory.result.count', count($rows));
        $span->setAttribute('memory.store.failure_count', $storeFailureCount);
        if ($error === null) {
            $span->setAttribute('content', $this->telemetry->config->redact('gen_ai.output.messages', Json::encode($rows)));
        }
        if ($error !== null) {
            $span->recordException($error);
        }

        $span->end();
    }

    /**
     * @param list<string> $storeNames
     * @param array<string, bool|int|float|string|null> $customTraceAttributes
     */
    public function startMemoryAddSpan(
        string $content,
        array $storeNames,
        array $customTraceAttributes = [],
    ): Span {
        $attributes = $this->attributes('memory.add');
        $attributes['memory.store.names'] = Json::encode(array_values($storeNames));
        $attributes['memory.store.count'] = count($storeNames);
        $attributes = array_replace($attributes, $customTraceAttributes);

        $span = $this->telemetry->startSpan('memory.add', $attributes);
        $span->setAttribute('content', $this->telemetry->config->redact('gen_ai.input.messages', $content));

        return $span;
    }

    public function endMemoryAddSpan(?Span $span, int $storeFailureCount = 0, ?\Throwable $error = null): void
    {
        if ($span === null || $span->isEnded()) {
            return;
        }

        $span->setAttribute('memory.store.failure_count', $storeFailureCount);
        if ($error !== null) {
            $span->recordException($error);
        }

        $span->end();
    }

    /**
     * @param array<string, bool|int|float|string|null> $customTraceAttributes
     */
    public function startMemoryInjectSpan(?int $maxEntries = null, array $customTraceAttributes = []): Span
    {
        $attributes = $this->attributes('memory.inject');
        if ($maxEntries !== null) {
            $attributes['memory.max_entries'] = $maxEntries;
        }
        $attributes = array_replace($attributes, $customTraceAttributes);

        return $this->telemetry->startSpan('memory.inject', $attributes);
    }

    public function endMemoryInjectSpan(?Span $span, bool $injected, int $entryCount = 0, bool $formatError = false): void
    {
        if ($span === null || $span->isEnded()) {
            return;
        }

        $span->setAttribute('memory.injected', $injected);
        $span->setAttribute('memory.entry.count', $entryCount);
        if ($formatError) {
            $span->setAttribute('memory.inject.format_error', true);
        }

        // Injection fails open, so there is no error parameter: a format failure ends the
        // span plainly with the format_error flag, exactly like upstream.
        $span->end();
    }

    /**
     * Starts a detached root span for background memory extraction.
     *
     * @param ?TelemetryContext $agentSpanContext Context of the scheduling agent run,
     *                                            recorded as plain attributes (upstream
     *                                            additionally renders a span link).
     * @param array<string, bool|int|float|string|null> $customTraceAttributes
     */
    public function startMemoryExtractSpan(
        string $storeName,
        int $messageCount,
        int $filteredCount = 0,
        ?string $extractor = null,
        ?TelemetryContext $agentSpanContext = null,
        array $customTraceAttributes = [],
    ): ContextualSpan {
        $attributes = $this->attributes('memory.extract');
        $attributes['memory.store.name'] = $storeName;
        $attributes['memory.message.count'] = $messageCount;
        $attributes['memory.message.filtered_count'] = $filteredCount;
        if ($extractor !== null) {
            $attributes['memory.extractor'] = $extractor;
        }
        if ($agentSpanContext !== null && $this->isValidSpanContext($agentSpanContext)) {
            $attributes['memory.parent.trace_id'] = $agentSpanContext->traceId;
            $attributes['memory.parent.span_id'] = $agentSpanContext->spanId;
        }
        $attributes = array_replace($attributes, $customTraceAttributes);

        return CurrentContext::run(null, fn(): ContextualSpan => $this->telemetry->startSpan('memory.extract', $attributes));
    }

    public function endMemoryExtractSpan(?Span $span, ?int $entryCount = null, ?\Throwable $error = null): void
    {
        if ($span === null || $span->isEnded()) {
            return;
        }

        if ($entryCount !== null) {
            $span->setAttribute('memory.entry.count', $entryCount);
        }
        if ($error !== null) {
            $span->recordException($error);
        }

        $span->end();
    }

    /** @return array<string, bool|int|float|string|null> */
    private function attributes(string $operation): array
    {
        return array_replace($this->telemetry->config->attributes, [
            'service.name' => $this->telemetry->config->serviceName,
            'gen_ai.operation.name' => $operation,
        ]);
    }

    /**
     * @param mixed $entry
     * @return array{content: mixed, store_name: ?string, metadata: ?array<string, mixed>}
     */
    private static function entryRow(mixed $entry): array
    {
        if ($entry instanceof MemoryEntry) {
            return [
                'content' => $entry->content,
                'store_name' => $entry->storeName,
                'metadata' => $entry->metadata,
            ];
        }

        if (is_array($entry)) {
            /** @var array{content: mixed, store_name?: ?string, metadata?: ?array<string, mixed>} $entry */
            return [
                'content' => $entry['content'] ?? null,
                'store_name' => $entry['store_name'] ?? null,
                'metadata' => $entry['metadata'] ?? null,
            ];
        }

        throw new \InvalidArgumentException('Memory entries must be MemoryEntry instances or associative arrays.');
    }

    private static function isValidSpanContext(TelemetryContext $context): bool
    {
        // Mirrors OpenTelemetry's context validity: identifiers must not be all-zero.
        return $context->traceId !== str_repeat('0', strlen($context->traceId))
            && $context->spanId !== str_repeat('0', strlen($context->spanId));
    }
}
