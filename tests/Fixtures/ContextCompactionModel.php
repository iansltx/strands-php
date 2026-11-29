<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Messages\Message;
use Strands\Messages\SummaryBlock;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Models\SummarizeOptions;
use Strands\Models\SummarizeResult;
use Strands\Models\Usage;

final class ContextCompactionModel extends Model
{
    /** @var list<list<Message>> */
    public array $requests = [];

    /** @var list<array{list<Message>, ?SummarizeOptions}> */
    public array $summaries = [];

    public ?\Closure $beforeSummary = null;

    public function __construct(public readonly SummaryBlock $summary)
    {
        parent::__construct([
            'modelId' => 'claude-opus-5-5',
            'modelInfo' => ['capabilities' => ['serverSideSummary' => true]],
        ]);
    }

    public function providerName(): string
    {
        return 'anthropic';
    }

    /** @param list<Message> $messages */
    public function summarize(array $messages, ?SummarizeOptions $options = null): SummarizeResult
    {
        $this->summaries[] = [$messages, $options];
        $this->beforeSummary?->__invoke();

        return new SummarizeResult([$this->summary], new Usage(inputTokens: 11, outputTokens: 4));
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(array $messages, ?StreamOptions $options = null): iterable
    {
        $this->requests[] = $messages;
        yield from Events::text('response');
    }
}
