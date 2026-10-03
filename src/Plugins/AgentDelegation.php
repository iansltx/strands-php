<?php

declare(strict_types=1);

namespace Strands\Plugins;

use Strands\Agent\Agent;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\AfterToolsEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\BeforeToolsEvent;
use Strands\Hooks\HookOrder;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\Model;
use Strands\Tools\AgentTool;

final class AgentDelegation implements Plugin, RuntimePlugin
{
    /** @var \WeakMap<Agent, int> */
    private \WeakMap $toolUseCounts;

    /** @var \WeakMap<Agent, string> */
    private \WeakMap $toolUseIds;

    public function __construct()
    {
        $this->toolUseCounts = new \WeakMap();
        $this->toolUseIds = new \WeakMap();
    }

    public function name(): string
    {
        return 'strands:agent-delegation';
    }

    public function decorateModel(Model $model): Model
    {
        return $model;
    }

    public function initialize(Agent $agent): void
    {
        if ($agent->model()->isStateful()) {
            foreach ($agent->toolRegistry()->all() as $tool) {
                if ($tool instanceof AgentTool && $tool->delegate) {
                    throw new \InvalidArgumentException(
                        'Delegation tools (delegate=true) are not supported with stateful models. '
                        . 'Stateful models manage conversation state server-side, and delegation\'s early loop exit '
                        . 'would leave unclosed function calls on the server.',
                    );
                }
            }
        }

        $agent->addHook(BeforeToolsEvent::class, $this->beforeTools(...));
        $agent->addHook(AfterToolCallEvent::class, $this->afterToolCall(...));
        $agent->addHook(AfterToolsEvent::class, $this->afterTools(...), HookOrder::SDK_LAST);
        $agent->addHook(BeforeModelCallEvent::class, $this->beforeModelCall(...));
    }

    public function beforeTools(object $event): void
    {
        if (!$event instanceof BeforeToolsEvent || $event->agent->model()->isStateful()) {
            return;
        }

        $toolUses = $event->message->toolUses();
        $delegateCount = 0;
        foreach ($toolUses as $toolUse) {
            $tool = $event->agent->toolRegistry()->get($toolUse->name);
            if ($tool instanceof AgentTool && $tool->delegate) {
                $delegateCount++;
            }
        }
        $this->toolUseCounts[$event->agent] = count($toolUses);
        unset($this->toolUseIds[$event->agent]);
        if ($delegateCount > 0 && count($toolUses) > 1) {
            $event->cancel =
                'This tool call was not executed. A delegation tool must be the only '
                . 'tool called in a turn. Retry with a single delegation tool call or '
                . 'use only non-delegation tools.';
        }
    }

    public function afterToolCall(object $event): void
    {
        if (!$event instanceof AfterToolCallEvent || $event->agent->model()->isStateful()) {
            return;
        }
        if (!isset($this->toolUseCounts[$event->agent])) {
            return;
        }

        $tool = $event->selectedTool;
        $recordedId = isset($this->toolUseIds[$event->agent]) ? $this->toolUseIds[$event->agent] : null;
        if (!$tool instanceof AgentTool || !$tool->delegate) {
            if ($recordedId === $event->toolUse->toolUseId) {
                unset($this->toolUseIds[$event->agent]);
            }

            return;
        }
        if ($event->result->status === 'error') {
            unset($this->toolUseIds[$event->agent]);

            return;
        }
        $this->toolUseIds[$event->agent] = $event->toolUse->toolUseId;
    }

    public function afterTools(object $event): void
    {
        if (!$event instanceof AfterToolsEvent || $event->agent->model()->isStateful()) {
            return;
        }
        $toolUseId = isset($this->toolUseIds[$event->agent]) ? $this->toolUseIds[$event->agent] : null;
        if ($toolUseId === null) {
            return;
        }
        if ($event->agent->expectsStructuredOutput()) {
            return;
        }

        $result = null;
        foreach ($event->message->content as $block) {
            if ($block instanceof ToolResultBlock && $block->toolUseId === $toolUseId) {
                $result = $block;
                break;
            }
        }
        if (!$result instanceof ToolResultBlock || $result->status === 'error') {
            unset($this->toolUseIds[$event->agent]);

            return;
        }
        if ($this->isBlank($result)) {
            return;
        }

        $event->endTurn = $result->content;
    }

    public function beforeModelCall(object $event): void
    {
        if ($event instanceof BeforeModelCallEvent) {
            unset($this->toolUseCounts[$event->agent], $this->toolUseIds[$event->agent]);
        }
    }

    private function isBlank(ToolResultBlock $result): bool
    {
        if ($result->content === []) {
            return true;
        }
        foreach ($result->content as $block) {
            if (!$block instanceof TextBlock || $block->text !== '') {
                return false;
            }
        }

        return true;
    }
}
