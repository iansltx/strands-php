<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Agent;

use Generator;
use Strands\Agent\CancellationToken;
use Strands\Bidi\Agent\LocalBidiAgent;
use Strands\Exceptions\ConcurrentInvocationException;
use Strands\Experimental\Bidi\IO\BidiInput;
use Strands\Experimental\Bidi\IO\BidiOutput;
use Strands\Experimental\Bidi\Models\BidiModel;
use Strands\Experimental\Bidi\Types\BidiEvent;
use Strands\Experimental\Bidi\Types\BidiInputEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiTextInputEvent;
use Strands\Experimental\Hooks\BidiAgentInitializedEvent;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Sandbox\Sandbox;
use Strands\Storage\Storage;

final class BidiAgent extends LocalBidiAgent
{
    private BidiAgentLoop $loop;

    /**
     * @param iterable<mixed> $tools
     * @param list<Message> $messages
     * @param string|list<ContentBlock>|null $systemPrompt
     * @param array<class-string, callable(object): void|list<callable(object): void>> $hooks
     * @param array<string, mixed> $state
     */
    public function __construct(
        private readonly BidiModel $model,
        iterable $tools = [],
        string|array|null $systemPrompt = null,
        array $messages = [],
        string $id = "default",
        string $name = "Strands Agents",
        ?string $description = null,
        array $hooks = [],
        array $state = [],
        ?ToolExecutor $toolExecutor = null,
        ?Sandbox $sandbox = null,
        ?Storage $storage = null,
        ?Model $auxModel = null,
    ) {
        parent::__construct($tools, $systemPrompt, $messages, $id, $name, $description, $hooks, $state, $toolExecutor, $sandbox, $storage, $auxModel);
        $this->loop = new BidiAgentLoop($this);
        $this->dispatch(new BidiAgentInitializedEvent($this));
    }

    public function model(): BidiModel
    {
        return $this->model;
    }

    /** @param array<string, mixed> $invocationState */
    public function start(array $invocationState = []): void
    {
        if ($this->recordingTool) {
            throw new ConcurrentInvocationException('A recorded tool call is already active.');
        }
        if ($this->started) {
            throw new \RuntimeException(
                "agent already started | call stop before starting again",
            );
        }

        $this->cancellation = new CancellationToken();
        $this->deferredStop = false;
        $this->metrics->resetUsageMetrics();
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
        $this->cancellation->cancel();
        $this->loop->stop();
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
}
