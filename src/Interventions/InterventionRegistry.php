<?php

declare(strict_types=1);

namespace Strands\Interventions;

use Strands\Agent\Agent;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Hooks\HookOrder;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\Message;
use Strands\Support\Uuid5;

/** @internal Composes intervention actions through the SDK hook lifecycle. */
final readonly class InterventionRegistry
{
    /** @param list<InterventionHandler> $handlers */
    public function __construct(private array $handlers)
    {
    }

    public function register(Agent $agent): void
    {
        foreach ($this->handlers as $handler) {
            $handler->observeAgent($agent);
        }
        foreach ([BeforeInvocationEvent::class, BeforeModelCallEvent::class, BeforeToolCallEvent::class] as $class) {
            $agent->addHook($class, $this->dispatch(...), HookOrder::INTERVENTION_INPUT);
        }
        foreach ([AfterModelCallEvent::class, AfterToolCallEvent::class] as $class) {
            $agent->addHook($class, $this->dispatch(...), HookOrder::INTERVENTION_OUTPUT);
        }
    }

    private function dispatch(object $event): void
    {
        if (
            !$event instanceof BeforeInvocationEvent && !$event instanceof BeforeModelCallEvent && !$event instanceof BeforeToolCallEvent
            && !$event instanceof AfterModelCallEvent && !$event instanceof AfterToolCallEvent
        ) {
            return;
        }
        $feedback = [];
        foreach ($this->handlers as $handler) {
            if ($this->cancelled($event)) {
                return;
            }
            try {
                $action = match (true) {
                    $event instanceof BeforeInvocationEvent => $handler->beforeInvocation($event),
                    $event instanceof BeforeModelCallEvent => $handler->beforeModelCall($event),
                    $event instanceof BeforeToolCallEvent => $handler->beforeToolCall($event),
                    $event instanceof AfterModelCallEvent => $handler->afterModelCall($event),
                    $event instanceof AfterToolCallEvent => $handler->afterToolCall($event),
                };
                if ($action instanceof Guide) {
                    $feedback[] = '[' . $handler->name() . '] ' . $action->feedback;
                } elseif ($action instanceof Transform) {
                    ($action->apply)();
                } elseif ($action instanceof Deny) {
                    if ($this->deny($event, $action->reason)) {
                        return;
                    }
                } elseif ($action instanceof Confirm && $event instanceof BeforeToolCallEvent) {
                    if (!$this->confirm($event, $handler->name(), $action)) {
                        $event->cancel = 'CONFIRMATION_FAILED: ' . $action->prompt;
                        return;
                    }
                }
            } catch (InterruptException $error) {
                throw $error;
            } catch (\Throwable $error) {
                $onError = $handler->onError();
                if ($onError === OnError::Throw) {
                    throw $error;
                }
                if ($onError === OnError::Deny && $this->deny($event, 'Intervention failed: ' . $error->getMessage())) {
                    return;
                }
            }
        }
        if ($feedback !== [] && !$this->cancelled($event)) {
            $this->guide($event, implode("\n", $feedback));
        }
    }

    private function deny(BeforeInvocationEvent|BeforeModelCallEvent|BeforeToolCallEvent|AfterModelCallEvent|AfterToolCallEvent $event, string $reason): bool
    {
        if ($event instanceof BeforeInvocationEvent || $event instanceof BeforeModelCallEvent || $event instanceof BeforeToolCallEvent) {
            $event->cancel = 'DENIED: ' . $reason;
            return true;
        }

        return false;
    }

    private function cancelled(BeforeInvocationEvent|BeforeModelCallEvent|BeforeToolCallEvent|AfterModelCallEvent|AfterToolCallEvent $event): bool
    {
        return match (true) {
            $event instanceof BeforeToolCallEvent => $event->cancel !== false || $event->cancelTool !== false,
            $event instanceof BeforeModelCallEvent, $event instanceof BeforeInvocationEvent => $event->cancel !== false,
            default => false,
        };
    }

    private function confirm(BeforeToolCallEvent $event, string $name, Confirm $confirm): bool
    {
        $stored = self::confirmationFor($event, $name);
        $response = $stored === null ? $confirm->response : $stored->response;
        if ($response === null) {
            throw new InterruptException(new Interrupt(self::confirmationId($event, $name), $name, $confirm->prompt));
        }

        return ($confirm->evaluate ?? Confirm::defaultEvaluate(...))($response);
    }

    public static function confirmationFor(BeforeToolCallEvent $event, string $name): ?Interrupt
    {
        $id = self::confirmationId($event, $name);
        return array_find($event->agent->interrupts(), static fn (Interrupt $interrupt): bool => $interrupt->id === $id);
    }

    private static function confirmationId(BeforeToolCallEvent $event, string $name): string
    {
        return sprintf('v1:before_tool_call:%s:%s', $event->toolUse->toolUseId, Uuid5::of($name));
    }

    private function guide(BeforeInvocationEvent|BeforeModelCallEvent|BeforeToolCallEvent|AfterModelCallEvent|AfterToolCallEvent $event, string $feedback): void
    {
        if ($event instanceof BeforeInvocationEvent || $event instanceof BeforeToolCallEvent) {
            $event->cancel = 'GUIDANCE: ' . $feedback;
        } elseif ($event instanceof BeforeModelCallEvent) {
            $event->messages[] = Message::user($feedback);
        } elseif ($event instanceof AfterModelCallEvent) {
            $event->agent->setMessages([...$event->agent->messages(), Message::user($feedback)]);
            $event->retry = true;
        }
    }
}
