<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;

final class ScriptedModel extends Model
{
    /** @var list<list<ModelStreamEvent>> */
    private array $scripts;
    public int $calls = 0;

    /** @param list<list<ModelStreamEvent>> $scripts */
    public function __construct(array $scripts)
    {
        parent::__construct(["modelId" => "scripted"]);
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
        $script =
            $this->scripts[$this->calls] ??
            ($this->scripts[count($this->scripts) - 1] ?? []);
        $this->calls++;
        foreach ($script as $event) {
            yield $event;
        }
    }
}
