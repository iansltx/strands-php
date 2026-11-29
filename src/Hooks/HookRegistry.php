<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;

final class HookRegistry
{
    /** @var array<string, list<array{callback: callable(object): void, order: int, sequence: int}>> */
    private array $callbacks = [];

    private int $sequence = 0;

    /** @param callable(object): void $callback */
    public function add(
        string $eventClass,
        callable $callback,
        int $order = HookOrder::DEFAULT,
    ): callable {
        $entry = [
            "callback" => $callback,
            "order" => $order,
            "sequence" => $this->sequence++,
        ];
        $this->callbacks[$eventClass] ??= [];
        $insertAt = null;
        foreach ($this->callbacks[$eventClass] as $index => $registered) {
            if ($registered["order"] > $order) {
                $insertAt = $index;
                break;
            }
        }

        if ($insertAt === null) {
            $this->callbacks[$eventClass][] = $entry;
        } else {
            array_splice($this->callbacks[$eventClass], $insertAt, 0, [$entry]);
        }

        return function () use ($eventClass, $entry): void {
            $callbacks = $this->callbacks[$eventClass] ?? [];
            foreach ($callbacks as $index => $registered) {
                if ($registered["sequence"] === $entry["sequence"]) {
                    unset($callbacks[$index]);
                    /** @var list<array{callback: callable(object): void, order: int, sequence: int}> $callbacks */
                    $callbacks = array_values($callbacks);
                    $this->callbacks[$eventClass] = $callbacks;
                    break;
                }
            }
        };
    }

    /** @param callable(object): void $callback */
    public function addCallback(
        string $eventClass,
        callable $callback,
        int $order = HookOrder::DEFAULT,
    ): callable {
        return $this->add($eventClass, $callback, $order);
    }

    public function addProvider(HookProvider $provider): void
    {
        $provider->registerHooks($this);
    }

    /** @return list<Interrupt> */
    public function dispatch(object $event): array
    {
        $interrupts = [];
        foreach ($this->callbacksFor($event) as $callback) {
            try {
                $callback($event);
            } catch (InterruptException $exception) {
                $names = array_column($interrupts, null, 'name');
                foreach ($exception->interrupts as $interrupt) {
                    if (isset($names[$interrupt->name])) {
                        throw new \LogicException(
                            sprintf('Interrupt name "%s" was raised more than once.', $interrupt->name),
                            0,
                            $exception,
                        );
                    }
                }
                $interrupts = [...$interrupts, ...$exception->interrupts];
            }
        }

        return $interrupts;
    }

    /** @return list<callable(object): void> */
    private function callbacksFor(object $event): array
    {
        $entries = $this->callbacks[$event::class] ?? [];
        if (!$this->shouldReverseCallbacks($event)) {
            return array_map(
                static fn(array $entry): callable => $entry["callback"],
                $entries,
            );
        }

        $grouped = [];
        foreach ($entries as $entry) {
            $grouped[$entry["order"]] ??= [];
            $grouped[$entry["order"]][] = $entry;
        }
        ksort($grouped);

        $callbacks = [];
        foreach ($grouped as $orderedEntries) {
            foreach (array_reverse($orderedEntries) as $entry) {
                $callbacks[] = $entry["callback"];
            }
        }

        return $callbacks;
    }

    private function shouldReverseCallbacks(object $event): bool
    {
        if ($event instanceof HookEvent) {
            return $event->shouldReverseCallbacks();
        }

        $parts = explode("\\", $event::class);
        $shortName = end($parts);

        return is_string($shortName) && str_starts_with($shortName, "After");
    }
}
