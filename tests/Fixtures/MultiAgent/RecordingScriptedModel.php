<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures\MultiAgent;

use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;

/**
 * Scripted model that records the message list of every invocation, so tests can
 * assert which input a graph or swarm member actually received.
 */
final class RecordingScriptedModel extends Model
{
    /** @var list<list<ModelStreamEvent>> */
    private array $scripts;

    /** @var list<list<Message>> */
    public array $invocations = [];

    public int $calls = 0;

    /** @param list<list<ModelStreamEvent>> $scripts */
    public function __construct(array $scripts)
    {
        parent::__construct(["modelId" => "scripted-recording"]);
        $this->scripts = $scripts;
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(
        array $messages,
        ?StreamOptions $options = null,
    ): iterable {
        $this->invocations[] = $messages;
        $script =
            $this->scripts[$this->calls] ??
            ($this->scripts[count($this->scripts) - 1] ?? []);
        $this->calls++;
        foreach ($script as $event) {
            yield $event;
        }
    }
}
