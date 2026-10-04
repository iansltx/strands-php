<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;

/**
 * Scripted model that records every streamed input, for agentic-context tests.
 *
 * Scripts are served in order (the last repeats when calls exceed the list) and each
 * call captures the received messages and stream options.
 */
final class AgenticScriptedModel extends Model
{
    /**
     * @var list<list<Message>>
     */
    public array $inputs = [];

    /** @var list<StreamOptions|null> */
    public array $options = [];

    public int $calls = 0;

    /**
     * @param list<list<ModelStreamEvent>> $scripts
     */
    public function __construct(
        private readonly array $scripts,
        ?int $contextWindowLimit = null,
    ) {
        parent::__construct(['modelId' => 'agentic-scripted', 'contextWindowLimit' => $contextWindowLimit]);
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(array $messages, ?StreamOptions $options = null): iterable
    {
        $script = $this->scripts[$this->calls]
            ?? ($this->scripts !== [] ? $this->scripts[count($this->scripts) - 1] : []);
        $this->inputs[] = $messages;
        $this->options[] = $options;
        $this->calls++;

        return $script;
    }
}
