<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Memory\Extraction\ExtractionResult;
use Strands\Memory\Extraction\Extractor;
use Strands\Memory\Extraction\ExtractorContext;
use Strands\Messages\Message;

/**
 * A scripted Extractor whose extract() returns fixed entries and records calls,
 * mirroring the upstream test suites' fake extractors.
 */
final class UpstreamExtractionStub implements Extractor
{
    public int $extractCalls = 0;

    /** @var list<list<Message>> */
    public array $extractInputs = [];

    /** @var list<ExtractorContext|null> */
    public array $contexts = [];

    /** @var list<\Throwable|null> scripted outcomes; null resolves as success */
    public array $outcomes = [];

    /** @var list<ExtractionResult> */
    public array $entries;

    /** @param list<ExtractionResult> $entries */
    public function __construct(array $entries = [])
    {
        $this->entries = $entries;
    }

    /**
     * @param list<Message> $messages
     * @return list<ExtractionResult>
     */
    public function extract(array $messages, ?ExtractorContext $context = null): array
    {
        $this->extractCalls++;
        $this->extractInputs[] = $messages;
        $this->contexts[] = $context;
        if ($this->outcomes !== []) {
            $error = $this->outcomes[min($this->extractCalls - 1, count($this->outcomes) - 1)];
            if ($error !== null) {
                throw $error;
            }
        }

        return $this->entries;
    }
}
