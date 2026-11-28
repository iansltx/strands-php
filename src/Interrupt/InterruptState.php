<?php

declare(strict_types=1);

namespace Strands\Interrupt;

final class InterruptState implements \JsonSerializable
{
    /** @var array<string, Interrupt> */
    private array $interrupts = [];

    private bool $activated = false;

    /** @param list<Interrupt> $interrupts */
    public function activate(array $interrupts): void
    {
        $this->interrupts = [];
        foreach ($interrupts as $interrupt) {
            $this->interrupts[$interrupt->id] = $interrupt;
        }
        $this->activated = $this->interrupts !== [];
    }

    public function isActivated(): bool
    {
        return $this->activated;
    }

    /** @return list<Interrupt> */
    public function all(): array
    {
        return array_values($this->interrupts);
    }

    /**
     * Register the interrupt unless one with the same id is already live, setdefault-style:
     * the returned interrupt is the live one, so callers raise against the same object
     * that a resume() will later fill with the response.
     */
    public function registerIfAbsent(Interrupt $interrupt): Interrupt
    {
        $existing = $this->interrupts[$interrupt->id] ?? null;
        if ($existing instanceof Interrupt) {
            return $existing;
        }

        $this->interrupts[$interrupt->id] = $interrupt;

        return $interrupt;
    }

    /**
     * @param array<string, mixed>|list<array{interruptId: string, response: mixed}> $responses
     */
    public function resume(array $responses): void
    {
        if (!$this->activated) {
            throw new \LogicException('Agent is not waiting for interrupt responses.');
        }

        $normalized = $this->normalizeResponses($responses);
        foreach ($normalized as $interruptId => $response) {
            if (!isset($this->interrupts[$interruptId])) {
                throw new \InvalidArgumentException(
                    sprintf('Unknown interrupt "%s".', $interruptId),
                );
            }
            if ($response === null) {
                throw new \InvalidArgumentException(
                    sprintf('Interrupt "%s" requires a non-null response.', $interruptId),
                );
            }
        }

        foreach ($normalized as $interruptId => $response) {
            $this->interrupts[$interruptId]->response = $response;
        }
    }

    public function clear(): void
    {
        $this->interrupts = [];
        $this->activated = false;
    }

    /** @return array{interrupts: array<string, array<string, mixed>>, activated: bool} */
    public function toArray(): array
    {
        return [
            'interrupts' => array_map(
                static fn (Interrupt $interrupt): array => $interrupt->toArray(),
                $this->interrupts,
            ),
            'activated' => $this->activated,
        ];
    }

    /** @return array{interrupts: array<string, array<string, mixed>>, activated: bool} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $state = new self();
        $interrupts = $data['interrupts'] ?? [];
        if (is_array($interrupts)) {
            foreach ($interrupts as $interruptId => $interrupt) {
                if (!is_array($interrupt)) {
                    continue;
                }

                $state->interrupts[(string) $interruptId] = Interrupt::fromArray($interrupt);
            }
        }
        $state->activated = (bool) ($data['activated'] ?? false);

        return $state;
    }

    /**
     * @param array<string, mixed>|list<array{interruptId: string, response: mixed}> $responses
     * @return array<string, mixed>
     */
    private function normalizeResponses(array $responses): array
    {
        $normalized = [];
        foreach ($responses as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
                continue;
            }

            if (
                is_array($value)
                && isset($value['interruptId'])
                && is_string($value['interruptId'])
                && array_key_exists('response', $value)
            ) {
                $normalized[$value['interruptId']] = $value['response'];
                continue;
            }

            throw new \InvalidArgumentException(
                'Interrupt responses must be keyed by interrupt id or contain interruptId/response pairs.',
            );
        }

        return $normalized;
    }
}
