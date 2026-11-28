<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Agent\Agent;
use Strands\Injection\InjectionContext;
use Strands\Injection\InjectionTrigger;
use Strands\Injection\MessageInjection;
use Strands\Messages\ContentBlock;
use Strands\Messages\InjectedBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Middleware\InvokeModelContext;
use Strands\Middleware\MiddlewareStages;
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
        $agent->addMiddleware(MiddlewareStages::invokeModel()->input(), $this->inject(...));
    }

    private function inject(mixed $value): InvokeModelContext
    {
        if (!$value instanceof InvokeModelContext) {
            throw new \TypeError('Context injection requires an InvokeModelContext.');
        }
        $history = $value->agent->messages();
        $storedIndex = count($history) - 1;
        $latest = $history[$storedIndex] ?? null;
        if (
            $latest === null || $latest->role !== Role::User ||
            array_any($latest->content, fn(ContentBlock $block): bool => $block instanceof InjectedBlock && $block->source === $this->pluginName)
        ) {
            return $value;
        }
        $messages = $value->messages;
        $index = $this->findMessage($messages, $latest);
        if ($index === null) {
            return $value;
        }
        $context = new InjectionContext($messages, $value->agent->appState, $value->agent);
        if (!MessageInjection::shouldInject($context, $this->trigger)) {
            return $value;
        }
        try {
            $text = ($this->renderContent)($context);
        } catch (\Throwable) {
            return $value;
        }
        if ($text === null || trim($text) === '') {
            return $value;
        }

        $block = new InjectedBlock($text, $this->pluginName);
        $position = count($latest->content);
        array_splice($history, $storedIndex, 1, [$this->insert($latest, $block, $position)]);
        array_splice($messages, $index, 1, [$this->insert($messages[$index], $block, $position)]);
        $value->agent->setMessages($history);

        return $value->withMessages($messages);
    }

    /** @param list<Message> $messages */
    private function findMessage(array $messages, Message $latest): ?int
    {
        foreach ($messages as $index => $message) {
            if ($message === $latest || ($latest->trackingId !== null && $latest->trackingId === $message->trackingId)) {
                return $index;
            }
        }

        return null;
    }

    private function insert(Message $message, InjectedBlock $block, int $position): Message
    {
        $content = $message->content;
        array_splice($content, $position, 0, [$block]);

        return new Message($message->role, $content, $message->metadata, $message->trackingId);
    }
}
