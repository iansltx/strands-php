<?php

declare(strict_types=1);

namespace Strands\Bidi\Agent;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\Sync\LocalMutex;
use Generator;
use Strands\Agent\CancellationToken;
use Strands\Agent\StateStore;
use Strands\Bidi\IO\InputStream;
use Strands\Bidi\IO\OutputStream;
use Strands\Bidi\Models\BidiModel;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Hooks\BidiAfterInvocationEvent;
use Strands\Experimental\Hooks\BidiAgentInitializedEvent;
use Strands\Experimental\Hooks\BidiBeforeInvocationEvent;
use Strands\Interrupt\InterruptException;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\Model;
use Strands\Runtime\AggregateException;
use Strands\Runtime\StopAll;
use Strands\Runtime\TaskGroup;
use Strands\Sandbox\Sandbox;
use Strands\Storage\Storage;

/** An agent that exchanges typed model events and input concurrently over a live connection. */
final class BidiAgent extends LocalBidiAgent
{
    private bool $starting = false;
    private bool $receiving = false;
    private DeferredCancellation $connectionCancellation;
    private StateStore $invocationState;
    private readonly LocalMutex $sendLock;

    /**
     * @param iterable<mixed> $tools
     * @param string|list<ContentBlock>|null $systemPrompt
     * @param list<Message> $messages
     * @param array<class-string, callable(object): void|list<callable(object): void>> $hooks
     * @param array<string, mixed> $state
     */
    public function __construct(
        private readonly BidiModel $model,
        iterable $tools = [],
        string|array|null $systemPrompt = null,
        array $messages = [],
        string $id = 'default',
        string $name = 'Strands Agent',
        ?string $description = null,
        array $hooks = [],
        array $state = [],
        ?Sandbox $sandbox = null,
        ?Storage $storage = null,
        ?Model $auxModel = null,
        private readonly int $toolConcurrency = 8,
    ) {
        if ($toolConcurrency < 1 || $toolConcurrency > 64) {
            throw new \InvalidArgumentException('Bidi tool concurrency must be between 1 and 64.');
        }
        parent::__construct($tools, $systemPrompt, $messages, $id, $name, $description, $hooks, $state, sandbox: $sandbox, storage: $storage, auxModel: $auxModel);
        $this->sendLock = new LocalMutex();
        $this->connectionCancellation = new DeferredCancellation();
        $this->invocationState = new StateStore();
        $this->dispatch(new BidiAgentInitializedEvent($this));
    }

    public function model(): BidiModel
    {
        return $this->model;
    }

    /** @param array<string, mixed> $invocationState */
    public function start(array $invocationState = [], ?Cancellation $cancellation = null): void
    {
        if ($this->starting || $this->started || $this->receiving || $this->recordingTool) {
            throw new \LogicException('Wait for the previous Bidi connection or tool call to finish.');
        }
        $this->starting = true;
        $this->connectionCancellation = new DeferredCancellation();
        $this->cancellation = new CancellationToken();
        $this->deferredStop = false;
        $this->invocationState = new StateStore($invocationState);
        $this->metrics->resetUsageMetrics();
        try {
            $interrupts = $this->dispatch(new BidiBeforeInvocationEvent($this));
            if ($interrupts !== []) {
                throw new InterruptException($interrupts[0], array_slice($interrupts, 1));
            }
            $connection = $this->connectionCancellation->getCancellation();
            $cancellation = $cancellation === null ? $connection : new CompositeCancellation($cancellation, $connection);
            $cancellation->throwIfRequested();
            $this->model->start($this->systemPromptText(), $this->toolSpecs(), $this->messages(), $cancellation);
            $cancellation->throwIfRequested();
            $this->started = true;
        } catch (\Throwable $error) {
            try {
                $this->model->stop();
            } catch (\Throwable $cleanup) {
                AggregateException::throwIfAny([$error, $cleanup]);
            }
            throw $error;
        } finally {
            $this->starting = false;
        }
    }

    public function send(string|BidiMessage|AudioDelta $input): void
    {
        $input = is_string($input) ? new BidiMessage([new TextBlock($input)]) : $input;
        if (
            $input instanceof BidiMessage && ($input->content === [] || array_any(
                $input->content,
                static fn (ContentBlock $block): bool => $block instanceof ToolResultBlock,
            ))
        ) {
            throw new \InvalidArgumentException('Bidi input requires user text, images, or an audio delta.');
        }
        $this->sendContent($input, recordInput: true);
    }

    /**
     * @internal
     * @param non-empty-list<ToolResultBlock> $results
     */
    public function sendToolResults(array $results): void
    {
        $this->sendContent(new BidiMessage($results), recordInput: false);
    }

    private function sendContent(BidiMessage|AudioDelta $input, bool $recordInput): void
    {
        $lock = $this->sendLock->acquire();
        try {
            if (!$this->started) {
                throw new \LogicException('Start the Bidi connection before sending input.');
            }
            if ($recordInput && $input instanceof BidiMessage) {
                $this->appendMessages(Message::user($input->content));
            }
            $this->model->send($input);
        } finally {
            $lock->release();
        }
    }

    /** @return Generator<int, BidiOutputEvent, mixed, void> */
    public function receive(?Cancellation $cancellation = null): Generator
    {
        if (!$this->started || $this->receiving) {
            throw new \LogicException('Receiving requires an active Bidi connection with a single reader.');
        }
        $this->receiving = true;
        try {
            $tasks = new BidiReceiveTasks(
                $this,
                $this->invocationState,
                $this->connectionCancellation->getCancellation(),
                $this->toolConcurrency,
            );
            yield from $tasks->events($cancellation);
        } finally {
            $this->receiving = false;
        }
    }

    public function stop(): void
    {
        if ($this->starting) {
            $this->connectionCancellation->cancel();
            return;
        }
        if (!$this->started) {
            return;
        }
        $this->started = false;
        $this->cancellation->cancel();
        $this->connectionCancellation->cancel();
        try {
            $this->model->stop();
        } finally {
            $this->dispatch(new BidiAfterInvocationEvent($this));
        }
    }

    /**
     * @param list<InputStream> $inputs
     * @param list<OutputStream> $outputs
     * @param array<string, mixed> $invocationState
     */
    public function run(
        array $inputs,
        array $outputs,
        array $invocationState = [],
        ?Cancellation $cancellation = null,
    ): void {
        $stops = [];
        $errors = [];
        $ownsConnection = false;
        try {
            $this->start($invocationState, $cancellation);
            $ownsConnection = true;
            foreach ([...$inputs, ...$outputs] as $stream) {
                $stops[] = $stream->stop(...);
                $stream->start($this);
            }
            new TaskGroup(max(1, count($inputs)))->run(function (TaskGroup $tasks, Cancellation $cancellation) use ($inputs, $outputs): void {
                $stopInputs = new DeferredCancellation();
                $readCancellation = new CompositeCancellation($cancellation, $stopInputs->getCancellation());
                foreach ($inputs as $input) {
                    $tasks->spawn(function () use ($input, $readCancellation, $stopInputs): void {
                        try {
                            while (($value = $input->read($readCancellation)) !== null) {
                                $readCancellation->throwIfRequested();
                                $this->send($value);
                            }
                        } catch (CancelledException $error) {
                            if (!$stopInputs->isCancelled()) {
                                throw $error;
                            }
                        }
                    });
                }
                try {
                    foreach ($this->receive($cancellation) as $event) {
                        foreach ($outputs as $output) {
                            $output->write($event, $cancellation);
                        }
                    }
                } finally {
                    $stopInputs->cancel();
                }
            }, $cancellation);
        } catch (\Throwable $error) {
            $errors[] = $error;
        } finally {
            try {
                StopAll::run($ownsConnection ? [...$stops, $this->stop(...)] : $stops);
            } catch (\Throwable $error) {
                $errors[] = $error;
            }
        }
        AggregateException::throwIfAny($errors);
    }
}
