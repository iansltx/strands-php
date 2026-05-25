<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Closure;
use Strands\Agent\Agent;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Interrupt\Interrupt;
use Strands\Messages\Message;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;

final class SteeringHandler implements Plugin, RuntimePlugin
{
    private SteeringContext $steeringContext;

    private ?Closure $beforeTool;

    private ?Closure $afterModel;

    /** @var list<object> */
    private array $contextProviders;

    /**
     * @param null|callable(Agent, ToolUseBlock, SteeringContext): (SteeringAction|array<string, mixed>|string|null) $beforeTool
     * @param null|callable(Agent, Message, SteeringContext): (SteeringAction|array<string, mixed>|string|null) $afterModel
     * @param iterable<object> $contextProviders
     */
    public function __construct(
        ?callable $beforeTool = null,
        ?callable $afterModel = null,
        iterable $contextProviders = [],
        private readonly string $pluginName = "steering",
        private readonly string $stateKey = "steering",
    ) {
        if ($this->pluginName === "") {
            throw new \InvalidArgumentException("Plugin name cannot be empty.");
        }

        if ($this->stateKey === "") {
            throw new \InvalidArgumentException("State key cannot be empty.");
        }

        $this->steeringContext = new SteeringContext();
        $this->beforeTool =
            $beforeTool === null ? null : Closure::fromCallable($beforeTool);
        $this->afterModel =
            $afterModel === null ? null : Closure::fromCallable($afterModel);
        $this->contextProviders = [];

        foreach ($contextProviders as $provider) {
            if (!is_object($provider)) {
                throw new \InvalidArgumentException(
                    "Steering context providers must be objects.",
                );
            }

            $this->contextProviders[] = $provider;
        }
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
        foreach ($this->contextCallbacks() as $callback) {
            $agent->addHook($callback->eventClass, function (
                object $event,
            ) use ($callback): void {
                $callback($event, $this->steeringContext);
            });
        }

        if ($this->afterModel instanceof Closure) {
            $agent->addHook(AfterModelCallEvent::class, function (
                object $event,
            ): void {
                if (
                    $event instanceof AfterModelCallEvent &&
                    $event->message !== null
                ) {
                    $this->afterModelAction($event->agent, $event->message);
                }
            });
        }

        if ($this->beforeTool instanceof Closure) {
            $registry = $agent->toolRegistry();
            foreach ($registry->all() as $tool) {
                if ($tool instanceof SteeringTool) {
                    continue;
                }

                $registry->add(new SteeringTool($tool, $this));
            }
        }
    }

    public function context(): SteeringContext
    {
        return $this->steeringContext;
    }

    public function beforeToolAction(
        Agent $agent,
        ToolUseBlock $toolUse,
    ): SteeringAction {
        $action =
            $this->beforeTool instanceof Closure
                ? $this->normalizeAction(
                    ($this->beforeTool)(
                        $agent,
                        $toolUse,
                        $this->steeringContext,
                    ),
                    SteeringAction::proceed(
                        "Default implementation: allowing tool execution.",
                    ),
                )
                : SteeringAction::proceed(
                    "Default implementation: allowing tool execution.",
                );

        $this->recordAction($agent, "tool", $toolUse->name, $action);

        return $action;
    }

    public function afterModelAction(
        Agent $agent,
        Message $message,
    ): SteeringAction {
        $action =
            $this->afterModel instanceof Closure
                ? $this->normalizeAction(
                    ($this->afterModel)(
                        $agent,
                        $message,
                        $this->steeringContext,
                    ),
                    SteeringAction::proceed(
                        "Default implementation: accepting model response.",
                    ),
                )
                : SteeringAction::proceed(
                    "Default implementation: accepting model response.",
                );

        $this->recordAction($agent, "model", $message->role->value, $action);

        return $action;
    }

    public function interruptForTool(
        ToolUseBlock $toolUse,
        SteeringAction $action,
    ): Interrupt {
        $interruptId = sprintf(
            "steering-%s-%s",
            $toolUse->toolUseId,
            substr(sha1($action->reason), 0, 8),
        );

        return new Interrupt(
            id: $interruptId,
            name: sprintf("steering_input_%s", $toolUse->name),
            reason: ["message" => $action->reason],
        );
    }

    public function approvalFor(Agent $agent, Interrupt $interrupt): ?bool
    {
        foreach ($agent->interrupts() as $activeInterrupt) {
            if ($activeInterrupt->id !== $interrupt->id) {
                continue;
            }

            if ($activeInterrupt->response === null) {
                return null;
            }

            return $this->responseAllowsProceeding($activeInterrupt->response);
        }

        return null;
    }

    /** @return list<SteeringContextCallback> */
    private function contextCallbacks(): array
    {
        $callbacks = [];
        foreach ($this->contextProviders as $provider) {
            foreach ($this->callbacksForProvider($provider) as $callback) {
                $callbacks[] = $callback;
            }
        }

        return $callbacks;
    }

    /** @return iterable<SteeringContextCallback> */
    private function callbacksForProvider(object $provider): iterable
    {
        if ($provider instanceof SteeringContextProvider) {
            return $provider->contextCallbacks();
        }

        foreach (["contextCallbacks", "contextProviders"] as $method) {
            if (!is_callable([$provider, $method])) {
                continue;
            }

            $callbacks = Closure::fromCallable([$provider, $method])();
            if (!is_iterable($callbacks)) {
                throw new \InvalidArgumentException(
                    "Steering context provider methods must return an iterable.",
                );
            }

            return $callbacks;
        }

        throw new \InvalidArgumentException(
            "Steering context providers must implement SteeringContextProvider or expose contextCallbacks().",
        );
    }

    private function normalizeAction(
        mixed $action,
        SteeringAction $default,
    ): SteeringAction {
        if ($action === null) {
            return $default;
        }

        if ($action instanceof SteeringAction) {
            return $action;
        }

        if (is_string($action)) {
            return SteeringAction::guide($action);
        }

        if (is_array($action)) {
            return new SteeringAction(
                type: (string) ($action["type"] ??
                    SteeringAction::TYPE_PROCEED),
                reason: (string) ($action["reason"] ?? ""),
            );
        }

        throw new \InvalidArgumentException(
            "Steering callbacks must return a SteeringAction, action array, string guidance, or null.",
        );
    }

    private function responseAllowsProceeding(mixed $response): bool
    {
        if (is_bool($response)) {
            return $response;
        }

        if (is_string($response)) {
            return !in_array(
                strtolower(trim($response)),
                [
                    "",
                    "0",
                    "false",
                    "no",
                    "deny",
                    "denied",
                    "reject",
                    "rejected",
                ],
                true,
            );
        }

        return $response !== null;
    }

    private function recordAction(
        Agent $agent,
        string $scope,
        string $target,
        SteeringAction $action,
    ): void {
        $state = $this->pluginState($agent);
        $actions = $state["actions"] ?? [];
        if (!is_array($actions)) {
            $actions = [];
        }

        $entry = [
            "scope" => $scope,
            "target" => $target,
            "action" => $action->jsonSerialize(),
        ];
        $actions[] = $entry;
        $state["actions"] = array_values($actions);
        $state["last_action"] = $entry;

        $agent->appState->set($this->stateKey, $state);
    }

    /** @return array<string, mixed> */
    private function pluginState(Agent $agent): array
    {
        $state = $agent->appState->get($this->stateKey, []);

        return is_array($state) ? $state : [];
    }
}
