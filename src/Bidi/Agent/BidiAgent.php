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
use Strands\Bidi\Hooks\BidiAfterConnectionRestartEvent;
use Strands\Bidi\Hooks\BidiBargeInHookEvent;
use Strands\Bidi\Hooks\BidiBeforeConnectionRestartEvent;
use Strands\Bidi\Hooks\BidiResponseStopHookEvent;
use Strands\Bidi\IO\InputStream;
use Strands\Bidi\IO\OutputStream;
use Strands\Bidi\Models\BidiModel;
use Strands\Bidi\Models\ConnectionConfig;
use Strands\Bidi\Models\RestartableBidiModel;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiBargeInEvent;
use Strands\Bidi\Types\BidiConnectionRestartEvent;
use Strands\Bidi\Types\BidiMessage;
use Strands\Bidi\Types\BidiOutputEvent;
use Strands\Bidi\Types\BidiResponseStartEvent;
use Strands\Bidi\Types\BidiResponseStopEvent;
use Strands\Bidi\Types\BidiTranscriptStartEvent;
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
use Strands\Session\IdentifiedSessionManager;
use Strands\Session\SaveLatestStrategy;
use Strands\Session\SessionManager;
use Strands\Session\SnapshotSessionManager;
use Strands\Storage\Storage;
use Strands\Support\Identifier;
use Strands\Telemetry\Telemetry;

/** An agent that exchanges typed model events and input concurrently over a live connection. */
final class BidiAgent extends LocalBidiAgent
{
    private bool $starting = false;
    private bool $receiving = false;
    private bool $awaitingResponse = false;
    private bool $responseActive = false;
    private ?BidiReceiveTasks $receiver = null;
    private ?BidiSessionTrace $trace = null;
    private DeferredCancellation $connectionCancellation;
    private StateStore $invocationState;
    private readonly LocalMutex $sendLock;
    private readonly LocalMutex $sessionLock;
    private readonly ?string $sessionId;
    private readonly SaveLatestStrategy $saveLatestOn;
    /** @var \Closure(self): bool|null */
    private readonly ?\Closure $snapshotTrigger;

    /**
     * @param iterable<mixed> $tools
     * @param string|list<ContentBlock>|null $systemPrompt
     * @param list<Message> $messages
     * @param array<class-string, callable(object): void|list<callable(object): void>> $hooks
     * @param array<string, mixed> $state
     * @param (callable(self): bool)|null $snapshotTrigger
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
        private readonly ?SessionManager $sessionManager = null,
        ?string $sessionId = null,
        bool $autoLoadSession = true,
        private readonly bool $autoSaveSession = true,
        ?SaveLatestStrategy $saveLatestOn = null,
        ?callable $snapshotTrigger = null,
        private readonly ?Telemetry $telemetry = null,
    ) {
        if ($toolConcurrency < 1 || $toolConcurrency > 64) {
            throw new \InvalidArgumentException('Bidi tool concurrency must be between 1 and 64.');
        }
        parent::__construct($tools, $systemPrompt, $messages, $id, $name, $description, $hooks, $state, sandbox: $sandbox, storage: $storage, auxModel: $auxModel);
        $this->sendLock = new LocalMutex();
        $this->sessionLock = new LocalMutex();
        $this->connectionCancellation = new DeferredCancellation();
        $this->invocationState = new StateStore();
        $identifiedSession = $sessionManager instanceof IdentifiedSessionManager ? $sessionManager->sessionId() : null;
        if ($identifiedSession !== null && $sessionId !== null && $identifiedSession !== $sessionId) {
            throw new \InvalidArgumentException('The Bidi session id must match the session manager.');
        }
        $this->sessionId = $sessionManager === null ? null : Identifier::validate($sessionId ?? $identifiedSession ?? bin2hex(random_bytes(4)));
        $this->saveLatestOn = $saveLatestOn ?? ($sessionManager instanceof SnapshotSessionManager ? $sessionManager->saveLatestOn() : SaveLatestStrategy::Invocation);
        $this->snapshotTrigger = $snapshotTrigger === null ? null : \Closure::fromCallable($snapshotTrigger);
        if ($sessionManager instanceof SnapshotSessionManager) {
            $sessionManager->initializeSession($this, $autoLoadSession, $autoSaveSession);
            if ($autoLoadSession) {
                $sessionManager->restoreSnapshot($this);
            }
        } elseif ($autoLoadSession && $this->sessionId !== null && $sessionManager !== null) {
            $snapshot = $sessionManager->loadLatest($this->sessionId);
            if ($snapshot !== null) {
                $this->loadSnapshot($snapshot);
            }
        }
        $this->dispatch(new BidiAgentInitializedEvent($this));
    }

    public function model(): BidiModel
    {
        return $this->model;
    }

    /** @internal */
    public function connectionConfig(): ConnectionConfig
    {
        return $this->model instanceof RestartableBidiModel ? $this->model->connectionConfig() : new ConnectionConfig();
    }

    /** @internal */
    public function turnInProgress(): bool
    {
        return $this->awaitingResponse || $this->responseActive;
    }

    /** @internal */
    public function observeTurn(BidiOutputEvent $event): void
    {
        if ($event instanceof BidiResponseStartEvent) {
            $this->responseActive = true;
            $this->awaitingResponse = false;
        } elseif ($event instanceof BidiTranscriptStartEvent && $event->role === 'user') {
            $this->awaitingResponse = true;
        } elseif ($event instanceof BidiBargeInEvent) {
            $this->responseActive = false;
            $this->dispatch(new BidiBargeInHookEvent($this));
        } elseif ($event instanceof BidiResponseStopEvent) {
            $this->resetTurn();
            $this->dispatch(new BidiResponseStopHookEvent($this, $event->responseId));
        } elseif ($event instanceof BidiConnectionRestartEvent) {
            $this->resetTurn();
        }
    }

    private function resetTurn(): void
    {
        $this->awaitingResponse = false;
        $this->responseActive = false;
    }

    public function sessionId(): ?string
    {
        return $this->sessionId;
    }

    public function sessionManager(): ?SessionManager
    {
        return $this->sessionManager;
    }

    public function appendMessages(Message ...$messages): void
    {
        parent::appendMessages(...$messages);
        if ($messages !== [] && $this->saveLatestOn === SaveLatestStrategy::Message) {
            $this->persistSession();
        }
    }

    public function updateMessage(Message $message): void
    {
        parent::updateMessage($message);
        if ($message->trackingId !== null && $this->saveLatestOn === SaveLatestStrategy::Message) {
            $this->persistSession();
        }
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
        $this->resetTurn();
        $this->metrics->resetUsageMetrics();
        try {
            $interrupts = $this->dispatch(new BidiBeforeInvocationEvent($this));
            if ($interrupts !== []) {
                throw new InterruptException($interrupts[0], array_slice($interrupts, 1));
            }
            $connection = $this->connectionCancellation->getCancellation();
            $cancellation = $cancellation === null ? $connection : new CompositeCancellation($cancellation, $connection);
            $cancellation->throwIfRequested();
            $this->trace = new BidiSessionTrace($this->telemetry ?? Telemetry::current(), $this);
            $this->startModel($cancellation);
            $this->started = true;
        } catch (\Throwable $error) {
            $this->trace?->noteFailure($error);
            try {
                $this->model->stop();
            } catch (\Throwable $cleanup) {
                AggregateException::throwIfAny([$error, $cleanup]);
            } finally {
                $this->trace?->end();
                $this->trace = null;
            }
            throw $error;
        } finally {
            $this->starting = false;
        }
    }

    private function startModel(Cancellation $cancellation): void
    {
        $span = $this->trace?->connect($this->model->modelId());
        $scope = $span?->activate();
        $failure = null;
        try {
            $this->model->start($this->systemPromptText(), $this->toolSpecs(), $this->messages(), $cancellation);
            $cancellation->throwIfRequested();
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            $scope?->detach();
            BidiSessionTrace::finish($span, $failure);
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
        $scope = $this->trace?->activate();
        try {
            if (!$this->started) {
                throw new \LogicException('Start the Bidi connection before sending input.');
            }
            if ($recordInput && $input instanceof BidiMessage) {
                $this->awaitingResponse = true;
                $this->appendMessages(Message::user($input->content));
            }
            $this->model->send($input);
        } finally {
            $scope?->detach();
            $lock->release();
        }
    }

    /** @internal Replace a provider connection without resetting the agent invocation or running tools again. */
    public function restartConnection(BidiConnectionRestartEvent $restart, Cancellation $cancellation): void
    {
        $lock = $this->sendLock->acquire();
        $failure = null;
        $span = null;
        $scope = null;
        try {
            $span = $this->trace?->restart($restart);
            $scope = $span?->activate();
            $cancellation->throwIfRequested();
            $this->persistSession();
            $interrupts = $this->dispatch(new BidiBeforeConnectionRestartEvent($this, $restart));
            if ($interrupts !== []) {
                throw new InterruptException($interrupts[0], array_slice($interrupts, 1));
            }
            $cancellation->throwIfRequested();
            if ($this->model instanceof RestartableBidiModel) {
                $this->model->restart($this->systemPromptText(), $this->toolSpecs(), $this->messages(), $cancellation);
            } else {
                $this->model->stop();
                $cancellation->throwIfRequested();
                $this->model->start($this->systemPromptText(), $this->toolSpecs(), $this->messages(), $cancellation);
            }
            if ($cancellation->isRequested()) {
                $this->model->stop();
                $cancellation->throwIfRequested();
            }
            $this->resetTurn();
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            try {
                $this->dispatch(new BidiAfterConnectionRestartEvent($this, $restart, $failure));
            } catch (\Throwable $error) {
                $errors = $failure === null ? [$error] : [$failure, $error];
                $failure ??= $error;
                AggregateException::throwIfAny($errors);
            } finally {
                $scope?->detach();
                try {
                    BidiSessionTrace::finish($span, $failure);
                } finally {
                    $lock->release();
                }
            }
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
            $this->receiver = new BidiReceiveTasks(
                $this,
                $this->invocationState,
                $this->connectionCancellation->getCancellation(),
                $this->toolConcurrency,
                $this->trace,
            );
            yield from $this->receiver->events($cancellation);
        } finally {
            $this->receiver = null;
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
        $trace = $this->trace;
        $scope = $trace?->activate();
        try {
            StopAll::run([
                fn () => $this->receiver?->closePending(),
                $this->model->stop(...),
                $this->persistAfterInvocation(...),
                fn () => $this->dispatch(new BidiAfterInvocationEvent($this)),
            ]);
        } catch (\Throwable $error) {
            $trace?->noteFailure($error);
            throw $error;
        } finally {
            $this->trace = null;
            $scope?->detach();
            $trace?->end();
        }
    }

    /** @internal Save the conversation before a provider connection is replaced. */
    public function persistSession(bool $checkpoint = false): void
    {
        if (!$this->autoSaveSession || $this->sessionId === null || $this->sessionManager === null) {
            return;
        }
        $lock = $this->sessionLock->acquire();
        try {
            if ($this->sessionManager instanceof SnapshotSessionManager) {
                if ($checkpoint) {
                    $this->sessionManager->saveSnapshot($this);
                }
                $this->sessionManager->saveSnapshot($this, isLatest: true);
            } else {
                $this->sessionManager->save($this->sessionId, $this->takeSnapshot());
            }
        } finally {
            $lock->release();
        }
    }

    private function persistAfterInvocation(): void
    {
        if (!$this->autoSaveSession || $this->sessionManager === null) {
            return;
        }
        try {
            $checkpoint = $this->snapshotTrigger !== null && ($this->snapshotTrigger)($this);
        } catch (\Throwable) {
            $this->persistSession();
            return;
        }
        if ($checkpoint || $this->saveLatestOn !== SaveLatestStrategy::Trigger) {
            $this->persistSession($checkpoint);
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
            if ($ownsConnection) {
                $this->trace?->noteFailure($error);
            }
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
