<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Closure;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;

/**
 * Deterministic model for context-offloading tests.
 *
 * Token counts come from a per-block evaluator so strategies that gate on
 * `countTokens` stay deterministic and assertions can target specific blocks.
 * Streaming scripts reuse the ScriptedModel pattern so the same model serves
 * SummarizeStrategy flows through streamAggregated.
 */
final class TokenCountingModel extends Model
{
    /** @var Closure(ContentBlock): int */
    private Closure $blockCounter;

    /** @var list<list<ModelStreamEvent>> */
    private array $scripts;

    public int $calls = 0;

    /**
     * @param Closure(ContentBlock): int|null $blockCounter Token evaluator per
     *   content block. Defaults to one token per block.
     * @param list<list<ModelStreamEvent>> $scripts Streamed scripts served in
     *   order; the last script repeats when calls exceed the list.
     */
    public function __construct(
        ?Closure $blockCounter = null,
        array $scripts = [],
        ?int $contextWindowLimit = null,
    ) {
        parent::__construct([
            'modelId' => 'token-counter',
            'contextWindowLimit' => $contextWindowLimit,
        ]);
        $this->blockCounter = $blockCounter ?? static fn (): int => 1;
        $this->scripts = $scripts;
    }

    /**
     * Token counts keyed by spl_object_id per block, matching upstream
     * test styles that pin exact counts to specific block instances.
     *
     * @param array<int, int> $tokensByBlockId
     */
    public static function perBlock(
        array $tokensByBlockId,
        int $default = 1,
        ?int $contextWindowLimit = null,
    ): self {
        return new self(
            static fn (ContentBlock $block): int => $tokensByBlockId[spl_object_id($block)] ?? $default,
            [],
            $contextWindowLimit,
        );
    }

    /** @param list<Message> $messages */
    public function countTokens(array $messages, ?StreamOptions $options = null): int
    {
        $total = 0;
        foreach ($messages as $message) {
            foreach ($message->content as $block) {
                $total += ($this->blockCounter)($block);
            }
        }

        return $total;
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(array $messages, ?StreamOptions $options = null): iterable
    {
        $script = $this->scripts[$this->calls] ?? ($this->scripts[count($this->scripts) - 1] ?? []);
        $this->calls++;
        foreach ($script as $event) {
            yield $event;
        }
    }
}
