<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Exceptions\ContextWindowOverflowException;
use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;

/**
 * Deterministic model that raises ContextWindowOverflowException for its first
 * N stream calls and then serves a plain "ok" response, for overflow-recovery
 * tests against the agent loop and the context manager's retry hook.
 */
final class OverflowStreamingModel extends Model
{
    /** Deterministic call counter for overflow-recovery assertions. */
    public int $calls = 0;

    public function __construct(private readonly int $overflowsBeforeSuccess)
    {
        parent::__construct(['modelId' => 'overflow']);
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(array $messages, ?StreamOptions $options = null): iterable
    {
        $this->calls++;
        if ($this->calls <= $this->overflowsBeforeSuccess) {
            throw new ContextWindowOverflowException('context window overflow');
        }

        yield from Events::text('ok');
    }
}
