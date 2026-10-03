<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Agent\Agent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Injection\InjectionContext;
use Strands\Injection\InjectionTrigger;
use Strands\Injection\MessageInjection;
use Strands\Models\Model;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;

final readonly class ContextInjector implements Plugin, RuntimePlugin
{
    /** @var \Closure(InjectionContext): (string|null) */
    private \Closure $renderContent;

    /** @var \Closure(InjectionContext): bool|InjectionTrigger */
    private \Closure|InjectionTrigger $trigger;

    /**
     * @param callable(InjectionContext): (string|null) $renderContent
     * @param callable(InjectionContext): bool|InjectionTrigger $trigger
     */
    public function __construct(
        callable $renderContent,
        private string $pluginName = 'strands:context-injector',
        callable|InjectionTrigger $trigger = InjectionTrigger::UserTurn,
    ) {
        if ($pluginName === '') {
            throw new \InvalidArgumentException('Context injector name cannot be empty.');
        }
        $this->renderContent = \Closure::fromCallable($renderContent);
        $this->trigger = $trigger instanceof InjectionTrigger ? $trigger : \Closure::fromCallable($trigger);
    }

    public function name(): string
    {
        return $this->pluginName;
    }

    public function decorateModel(Model $model): Model
    {
        return $model;
    }

    public function initialize(Agent $agent): void
    {
        $agent->addHook(BeforeModelCallEvent::class, function (object $event): void {
            if (!$event instanceof BeforeModelCallEvent) {
                return;
            }
            $context = new InjectionContext($event->messages, $event->agent->appState, $event->agent);
            if (!MessageInjection::shouldInject($context, $this->trigger)) {
                return;
            }
            try {
                $text = ($this->renderContent)($context);
            } catch (\Throwable) {
                return;
            }
            if ($text !== null && trim($text) !== '') {
                $last = $event->messages[count($event->messages) - 1] ?? null;
                $event->messages = MessageInjection::fold($event->messages, $text);
                if ($last?->role === \Strands\Messages\Role::User) {
                    $event->dynamicTrailingBlocks++;
                }
            }
        });
    }
}
