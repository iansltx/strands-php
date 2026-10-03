<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;

/**
 * A fake model for extraction tests: records every call (messages and system
 * prompt) and yields a scripted plain-text assistant response, mirroring the
 * upstream MockedModelProvider. The last response repeats once exhausted.
 */
final class UpstreamExtractionRecordingModel extends Model
{
    public int $calls = 0;

    /** @var list<list<\Strands\Messages\Message>> */
    public array $inputs = [];

    /** @var list<StreamOptions|null> */
    public array $options = [];

    /** When true, the next stream() call throws; mirrors the upstream BoomModel. */
    public bool $failNext = false;

    /** @param list<string> $responses */
    public function __construct(private readonly array $responses)
    {
        parent::__construct(['modelId' => 'extraction-fake']);
    }

    /**
     * @param list<\Strands\Messages\Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(array $messages, ?StreamOptions $options = null): iterable
    {
        $this->inputs[] = $messages;
        $this->options[] = $options;
        $text = $this->responses[min($this->calls, count($this->responses) - 1)] ?? '';
        $this->calls++;
        if ($this->failNext) {
            $this->failNext = false;
            throw new \RuntimeException('model down');
        }

        yield from Events::text($text);
    }
}
