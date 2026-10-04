<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;

/**
 * Scripted model that records the model state it was handed and writes its own
 * entries into it during the call.
 *
 * Used to pin the InvokeModelStage model-state contract: middleware mutations of
 * ``agent.modelState`` must not leak into the call, while the provider's own writes
 * must survive it.
 */
final class ModelStateScriptedModel extends Model
{
    /** @var list<array<string, mixed>> */
    public array $observedState = [];

    /** @var list<list<Message>> */
    public array $inputs = [];

    public int $calls = 0;

    /**
     * @param list<list<ModelStreamEvent>> $scripts
     * @param array<string, mixed> $mutations Model-state entries written during the call.
     */
    public function __construct(
        private readonly array $scripts,
        private readonly array $mutations = [],
    ) {
        parent::__construct(['modelId' => 'model-state-scripted']);
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(array $messages, ?StreamOptions $options = null): iterable
    {
        $this->inputs[] = $messages;
        $this->observedState[] = $options?->modelState?->all() ?? [];
        foreach ($this->mutations as $key => $value) {
            $options?->modelState?->set($key, $value);
        }

        $script = $this->scripts[$this->calls]
            ?? ($this->scripts !== [] ? $this->scripts[count($this->scripts) - 1] : []);
        $this->calls++;
        foreach ($script as $event) {
            yield $event;
        }
    }
}
