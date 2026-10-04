<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures\MultiAgent;

use Strands\MultiAgent\MultiAgentEvent;
use Strands\MultiAgent\MultiAgentOrchestrator;
use Strands\MultiAgent\MultiAgentPlugin;

/**
 * Records its own lifecycle so tests can assert a multi-agent plugin is initialized once per
 * orchestrator rather than once per member or once per invocation.
 */
final class RecordingPlugin implements MultiAgentPlugin
{
    /** @var list<string> */
    public array $observed = [];

    public int $initializations = 0;
    public int $observedCalls = 0;

    /**
     * @param list<string> $observedTypes Event types this plugin wants to observe.
     */
    public function __construct(
        private readonly string $pluginName,
        private readonly array $observedTypes = ["multiAgentNodeStart"],
    ) {
    }

    public function name(): string
    {
        return $this->pluginName;
    }

    public function initializeMultiAgent(MultiAgentOrchestrator $orchestrator): void
    {
        $this->initializations++;
    }

    /** @return array<string, callable(MultiAgentEvent): void> */
    public function hooks(): array
    {
        $hooks = [];
        foreach ($this->observedTypes as $eventType) {
            $hooks[$eventType] = function (MultiAgentEvent $event): void {
                $this->observed[] = $event->type;
                $this->observedCalls++;
            };
        }

        return $hooks;
    }
}
