<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Agent;

use Generator;
use Strands\Agent\StateStore;
use Strands\Bidi\Types\BidiContentMetadata;
use Strands\Bidi\Types\BidiToolMetadata;
use Strands\Experimental\Bidi\Models\BidiModelTimeoutException;
use Strands\Experimental\Bidi\Types\BidiConnectionCloseEvent;
use Strands\Experimental\Bidi\Types\BidiConnectionRestartEvent;
use Strands\Experimental\Bidi\Types\BidiErrorEvent;
use Strands\Experimental\Bidi\Types\BidiInputEvent;
use Strands\Experimental\Bidi\Types\BidiInterruptionEvent as BidiStreamInterruptionEvent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;
use Strands\Experimental\Bidi\Types\BidiTextInputEvent;
use Strands\Experimental\Bidi\Types\BidiToolResultMessageEvent;
use Strands\Experimental\Bidi\Types\BidiToolUseStreamEvent;
use Strands\Experimental\Bidi\Types\BidiTranscriptStreamEvent;
use Strands\Experimental\Bidi\Types\BidiUsageEvent;
use Strands\Experimental\Hooks\BidiAfterConnectionRestartEvent;
use Strands\Experimental\Hooks\BidiAfterInvocationEvent;
use Strands\Experimental\Hooks\BidiBeforeConnectionRestartEvent;
use Strands\Experimental\Hooks\BidiBeforeInvocationEvent;
use Strands\Experimental\Hooks\BidiInterruptionEvent;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\ToolResultBlock;
use Strands\Models\Usage;

final class BidiAgentLoop
{
    private bool $started = false;

    private StateStore $invocationState;

    public function __construct(private readonly BidiAgent $agent)
    {
        $this->invocationState = new StateStore();
    }

    /** @param array<string, mixed> $invocationState */
    public function start(array $invocationState = []): void
    {
        if ($this->started) {
            throw new \RuntimeException(
                "loop already started | call stop before starting again",
            );
        }

        $this->invocationState = new StateStore($invocationState);
        $this->agent->dispatch(new BidiBeforeInvocationEvent($this->agent));
        $this->agent
            ->model()
            ->start(
                systemPrompt: $this->agent->systemPromptText(),
                tools: $this->agent->toolSpecs(),
                messages: $this->agent->messages(),
            );
        $this->started = true;
    }

    public function stop(): void
    {
        if (!$this->started) {
            return;
        }

        $this->started = false;
        try {
            $this->agent->model()->stop();
        } finally {
            $this->agent->dispatch(new BidiAfterInvocationEvent($this->agent));
        }
    }

    public function send(BidiInputEvent|ToolResultBlock $event): void
    {
        if (!$this->started) {
            throw new \RuntimeException(
                "loop not started | call start before sending",
            );
        }

        if ($event instanceof BidiTextInputEvent) {
            $this->agent->appendMessages($this->messageFromTextEvent($event));
        }

        $this->agent->model()->send($event);
    }

    /** @return Generator<int, BidiOutputEvent, mixed, void> */
    public function receive(): Generator
    {
        if (!$this->started) {
            throw new \RuntimeException(
                "loop not started | call start before receiving",
            );
        }

        try {
            foreach ($this->agent->model()->receive() as $event) {
                if ($event instanceof BidiModelTimeoutException) {
                    yield new BidiConnectionRestartEvent($event);
                    $restartException = $this->restartConnection($event);
                    if ($restartException instanceof \Throwable) {
                        yield new BidiErrorEvent($restartException);
                    }
                    continue;
                }

                if ($event instanceof \Throwable) {
                    yield new BidiErrorEvent($event);
                    continue;
                }

                if ($event instanceof BidiToolUseStreamEvent) {
                    yield $event;
                    yield from $this->executeToolUse($event);
                    if (!$this->agent->isStarted()) {
                        return;
                    }
                    continue;
                }

                if (
                    $event instanceof BidiTranscriptStreamEvent &&
                    $event->isFinal
                ) {
                    $this->agent->appendMessages(
                        $this->messageFromTranscript($event),
                    );
                }

                if ($event instanceof BidiStreamInterruptionEvent) {
                    $this->agent->dispatch(
                        new BidiInterruptionEvent(
                            $this->agent,
                            $event->reason,
                            $event->interruptedResponseId,
                        ),
                    );
                }
                if ($event instanceof BidiUsageEvent) {
                    $this->agent->eventLoopMetrics()->updateUsage(new Usage(
                        $event->inputTokens,
                        $event->outputTokens,
                        $event->cacheReadInputTokens,
                        $event->cacheWriteInputTokens,
                        $event->totalTokens,
                    ));
                }

                yield $event;

                if (
                    $event instanceof BidiConnectionCloseEvent &&
                    $event->reason === "user_request"
                ) {
                    break;
                }
            }
        } catch (\Throwable $exception) {
            yield new BidiErrorEvent($exception);
        }
    }

    /** @return Generator<int, BidiOutputEvent, mixed, void> */
    private function executeToolUse(BidiToolUseStreamEvent $event): Generator
    {
        $toolUse = $event->currentToolUse;
        $generator = $this->agent
            ->toolExecutor()
            ->stream($this->agent, $toolUse, $this->invocationState);
        foreach ($generator as $toolEvent) {
            yield $toolEvent;
        }

        $result = $generator->getReturn();
        $toolUseMessage = new BidiToolMetadata('tool_dispatch')->applyTo(new Message(Role::Assistant, [$toolUse]));
        $toolResultMessage = new BidiToolMetadata('tool_result')->applyTo(new Message(Role::User, [$result]));
        $this->agent->appendMessages($toolUseMessage, $toolResultMessage);
        yield new BidiToolResultMessageEvent($toolResultMessage);

        if ($this->shouldStopAfterToolUse($toolUse->name)) {
            yield new BidiConnectionCloseEvent(
                $this->connectionId(),
                "user_request",
            );
            $this->agent->cancel();

            return;
        }

        if ($this->started) {
            $this->send($result);
        }
    }

    private function shouldStopAfterToolUse(string $toolName): bool
    {
        $requestState = $this->invocationState->get("request_state", []);
        if (
            is_array($requestState) &&
            ($requestState["stop_event_loop"] ?? false) === true
        ) {
            return true;
        }

        return $toolName === 'stop_conversation' || $this->agent->shouldStopAfterTools();
    }

    private function connectionId(): string
    {
        $model = $this->agent->model();
        if (method_exists($model, "connectionId")) {
            $connectionId = $model->connectionId();
            if (is_string($connectionId) && $connectionId !== "") {
                return $connectionId;
            }
        }

        return "unknown";
    }

    private function restartConnection(
        BidiModelTimeoutException $timeoutError,
    ): ?\Throwable {
        $this->agent->dispatch(
            new BidiBeforeConnectionRestartEvent($this->agent, $timeoutError),
        );

        $exception = null;
        try {
            $this->agent->model()->stop();
            $this->agent
                ->model()
                ->start(
                    systemPrompt: $this->agent->systemPromptText(),
                    tools: $this->agent->toolSpecs(),
                    messages: $this->agent->messages(),
                    options: $timeoutError->restartConfig,
                );
        } catch (\Throwable $caught) {
            $exception = $caught;
        } finally {
            $this->agent->dispatch(
                new BidiAfterConnectionRestartEvent($this->agent, $exception),
            );
        }

        return $exception;
    }

    private function messageFromTextEvent(BidiTextInputEvent $event): Message
    {
        return new Message(
            role: $event->role === "assistant" ? Role::Assistant : Role::User,
            content: Message::user($event->text)->content,
        );
    }

    private function messageFromTranscript(
        BidiTranscriptStreamEvent $event,
    ): Message {
        return new BidiContentMetadata('transcript', 'complete')->applyTo(new Message(
            role: $event->role === "assistant" ? Role::Assistant : Role::User,
            content: Message::user($event->text)->content,
        ));
    }
}
