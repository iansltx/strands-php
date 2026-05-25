<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Agent;

use Generator;
use Strands\Experimental\Bidi\Models\BidiModel;
use Strands\Experimental\Bidi\Types\BidiEvent;
use Strands\Experimental\Bidi\Types\BidiInputEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiTextInputEvent;
use Strands\Experimental\Bidi\IO\BidiInput;
use Strands\Experimental\Bidi\IO\BidiOutput;
use Strands\Experimental\Hooks\BidiAgentInitializedEvent;
use Strands\Experimental\Hooks\BidiMessageAddedEvent;
use Strands\Hooks\HookRegistry;
use Strands\Interrupt\Interrupt;
use Strands\Messages\Message;
use Strands\Tools\ToolRegistry;
use Strands\Tools\ToolSpec;

final class BidiAgent
{
    /** @var list<Message> */
    private array $messages;

    private ToolRegistry $toolRegistry;

    private HookRegistry $hooks;

    private BidiAgentLoop $loop;

    private ToolExecutor $toolExecutor;

    private bool $started = false;

    /**
     * @param iterable<mixed> $tools
     * @param list<Message> $messages
     * @param array<string, callable(object): void|list<callable(object): void>> $hooks
     * @param array<string, mixed> $state
     */
    public function __construct(
        private readonly BidiModel $model,
        iterable $tools = [],
        private readonly ?string $systemPrompt = null,
        array $messages = [],
        public readonly string $id = "default",
        public readonly string $name = "Strands Agents",
        public readonly ?string $description = null,
        array $hooks = [],
        public array $state = [],
        ?ToolExecutor $toolExecutor = null,
    ) {
        if ($this->id === "") {
            throw new \InvalidArgumentException(
                "Bidi agent id cannot be empty.",
            );
        }
        if ($this->name === "") {
            throw new \InvalidArgumentException(
                "Bidi agent name cannot be empty.",
            );
        }

        $this->messages = array_values($messages);
        $this->toolRegistry = new ToolRegistry($tools);
        $this->toolExecutor = $toolExecutor ?? new ToolExecutor();
        $this->hooks = new HookRegistry();
        foreach ($hooks as $eventClass => $callbacks) {
            $callbackList = is_callable($callbacks) ? [$callbacks] : $callbacks;
            if (!is_iterable($callbackList)) {
                throw new \InvalidArgumentException(
                    "Bidi hook callbacks must be callable or iterable.",
                );
            }

            foreach ($callbackList as $callback) {
                if (!is_callable($callback)) {
                    throw new \InvalidArgumentException(
                        "Bidi hook callbacks must be callable.",
                    );
                }
                $this->addHook($eventClass, $callback);
            }
        }
        $this->loop = new BidiAgentLoop($this);
        $this->dispatch(new BidiAgentInitializedEvent($this));
    }

    public function model(): BidiModel
    {
        return $this->model;
    }

    public function systemPrompt(): ?string
    {
        return $this->systemPrompt;
    }

    /** @return list<Message> */
    public function messages(): array
    {
        return $this->messages;
    }

    public function toolRegistry(): ToolRegistry
    {
        return $this->toolRegistry;
    }

    public function toolExecutor(): ToolExecutor
    {
        return $this->toolExecutor;
    }

    /** @return list<ToolSpec> */
    public function toolSpecs(): array
    {
        return $this->toolRegistry->specs();
    }

    /** @return list<string> */
    public function toolNames(): array
    {
        return array_map(
            static fn(ToolSpec $spec): string => $spec->name,
            $this->toolSpecs(),
        );
    }

    /** @param callable(object): void $callback */
    public function addHook(string $eventClass, callable $callback): callable
    {
        return $this->hooks->add($eventClass, $callback);
    }

    /** @return list<Interrupt> */
    public function dispatch(object $event): array
    {
        return $this->hooks->dispatch($event);
    }

    /** @param array<string, mixed> $invocationState */
    public function start(array $invocationState = []): void
    {
        if ($this->started) {
            throw new \RuntimeException(
                "agent already started | call stop before starting again",
            );
        }

        $this->loop->start($invocationState);
        $this->started = true;
    }

    /** @param string|BidiInputEvent|array<string, mixed> $input */
    public function send(string|BidiInputEvent|array $input): void
    {
        if (!$this->started) {
            throw new \RuntimeException(
                "agent not started | call start before sending",
            );
        }

        if (is_string($input)) {
            $event = new BidiTextInputEvent($input);
        } elseif (is_array($input)) {
            $event = BidiEvent::fromArray($input);
            if (!$event instanceof BidiInputEvent) {
                throw new \InvalidArgumentException(
                    "Bidi array input must describe an input event.",
                );
            }
        } else {
            $event = $input;
        }

        $this->loop->send($event);
    }

    /** @return Generator<int, BidiOutputEvent, mixed, void> */
    public function receive(): Generator
    {
        if (!$this->started) {
            throw new \RuntimeException(
                "agent not started | call start before receiving",
            );
        }

        yield from $this->loop->receive();
    }

    public function stop(): void
    {
        if (!$this->started) {
            return;
        }

        $this->started = false;
        $this->loop->stop();
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    /**
     * @param list<BidiInput> $inputs
     * @param list<BidiOutput> $outputs
     * @param array<string, mixed> $invocationState
     */
    public function run(
        array $inputs,
        array $outputs,
        array $invocationState = [],
    ): void {
        $this->start($invocationState);
        try {
            foreach ([...$inputs, ...$outputs] as $io) {
                $io->start($this);
            }

            do {
                $sent = false;
                foreach ($inputs as $input) {
                    $event = $input->read();
                    if ($event instanceof BidiInputEvent) {
                        $this->send($event);
                        $sent = true;
                    }
                }
            } while ($sent);

            foreach ($this->receive() as $event) {
                foreach ($outputs as $output) {
                    $output->write($event);
                }
            }
        } finally {
            foreach ([...$outputs, ...$inputs] as $io) {
                $io->stop();
            }
            $this->stop();
        }
    }

    public function appendMessages(Message ...$messages): void
    {
        foreach ($messages as $message) {
            $this->messages[] = $message;
            $this->dispatch(new BidiMessageAddedEvent($this, $message));
        }
    }
}
