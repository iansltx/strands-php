<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Closure;
use Strands\Agent\Agent;
use Strands\Decisions\DecisionModel;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interrupt\Interrupt;
use Strands\Interrupt\InterruptException;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Plugins\InterventionPlugin;
use Strands\Support\Json;

final class HumanInTheLoop implements InterventionPlugin
{
    private const DEFAULT_PLUGIN_NAME = "strands:human-in-the-loop";
    private const DEFAULT_TRUST_STATE_KEY = "hitl:trustedTools";

    /** @var list<string> */
    private array $allowedTools;

    private ?Closure $evaluate;

    private ?Closure $evaluateTrust;

    private ?Closure $ask;

    /** @var (Closure(BeforeToolCallEvent): mixed)|null */
    private readonly ?Closure $classifier;

    /**
     * @param list<string> $allowedTools Tool names or wildcard patterns that bypass approval. Prefix with "!" to require approval.
     * @param null|callable(mixed): bool $evaluate Returns true when a human response approves execution.
     * @param null|callable(mixed): bool $evaluateTrust Returns true when a human response approves and trusts the tool.
     * @param null|'stdio'|callable(string): mixed $ask Inline approval source. Omit to use interrupt/resume.
     * @param bool|DecisionModel|callable(BeforeToolCallEvent): RiskDecision $classifier Risk classification for tools without an explicit rule.
     */
    public function __construct(
        array $allowedTools = [],
        private readonly bool $enableTrust = false,
        ?callable $evaluate = null,
        ?callable $evaluateTrust = null,
        string|callable|null $ask = null,
        private readonly string $pluginName = self::DEFAULT_PLUGIN_NAME,
        private readonly string $trustStateKey = self::DEFAULT_TRUST_STATE_KEY,
        bool|DecisionModel|callable $classifier = false,
    ) {
        if ($this->pluginName === "") {
            throw new \InvalidArgumentException("Plugin name cannot be empty.");
        }

        if ($this->trustStateKey === "") {
            throw new \InvalidArgumentException(
                "Trust state key cannot be empty.",
            );
        }

        $this->allowedTools = $this->normalizeAllowedTools($allowedTools);
        $this->evaluate =
            $evaluate === null ? null : Closure::fromCallable($evaluate);
        $this->evaluateTrust =
            $evaluateTrust === null
                ? null
                : Closure::fromCallable($evaluateTrust);
        $this->ask = self::resolveAsk($ask, $enableTrust);
        $this->classifier = match (true) {
            $classifier instanceof DecisionModel => RiskClassifier::decisionModel($classifier),
            $classifier === true => RiskClassifier::llm(),
            $classifier === false => null,
            default => Closure::fromCallable($classifier),
        };
    }

    /**
     * @param list<string> $allowedTools
     * @param null|'stdio'|callable(string): mixed $ask
     */
    public static function auto(array $allowedTools = [], string|callable|null $ask = null): self
    {
        return new self($allowedTools, ask: $ask, classifier: true);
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
        $agent->addHook(BeforeToolCallEvent::class, function (
            object $event,
        ): void {
            if ($event instanceof BeforeToolCallEvent) {
                $this->handle($event);
            }
        });
    }

    public function handle(BeforeToolCallEvent $event): void
    {
        if ($event->selectedTool === null || $event->cancel !== false || $event->cancelTool !== false) {
            return;
        }

        $toolUse = $event->toolUse;
        $agent = $event->agent;

        if (!$this->requiresApproval($agent, $toolUse->name)) {
            return;
        }

        $response = $this->responseFor($agent, $this->interruptIdFor($toolUse));
        $reason = null;
        if (!$response['found'] && !$this->matchesAnyNegatedPattern($toolUse->name) && $this->classifier !== null) {
            $decision = null;
            try {
                $decision = ($this->classifier)($event);
            } catch (\Throwable) {
                // An unavailable classifier can only escalate to a human.
            }
            if ($event->cancellationSignal?->isCancelled()) {
                $event->cancel = 'Tool execution cancelled.';
                return;
            }
            if ($decision instanceof RiskDecision) {
                if (!$decision->requiresApproval) {
                    return;
                }
                $reason = $decision->reason;
            }
        }
        $prompt = $this->promptForTool($toolUse);
        if ($reason !== null && trim($reason) !== '') {
            $prompt .= ' Risk assessment: ' . $reason;
        }

        if ($this->ask instanceof Closure) {
            $response = ($this->ask)($prompt);
            if ($response === null) {
                $event->cancel = $this->deniedMessage($toolUse->name);
                return;
            }
            $approved = $this->evaluateAndMaybeTrust(
                $agent,
                $toolUse->name,
                $response,
            );
            if ($approved) {
                return;
            }

            $event->cancel = $this->deniedMessage($toolUse->name);

            return;
        }

        $interrupt = $this->interruptForTool($toolUse, $prompt);
        if (!$response["found"]) {
            throw new InterruptException($interrupt);
        }

        $approved = $this->evaluateAndMaybeTrust(
            $agent,
            $toolUse->name,
            $response["value"],
        );
        if ($approved) {
            return;
        }

        $event->cancel = $this->deniedMessage($toolUse->name);
    }

    public function interruptForTool(
        ToolUseBlock $toolUse,
        string $prompt,
    ): Interrupt {
        return new Interrupt(
            id: $this->interruptIdFor($toolUse),
            name: sprintf(
                "human_in_the_loop_%s",
                $this->sanitizeName($toolUse->name),
            ),
            reason: [
                "message" => $prompt,
                "tool" => $toolUse->name,
                "toolUseId" => $toolUse->toolUseId,
                "input" => $toolUse->input,
                "trustEnabled" => $this->enableTrust,
            ],
        );
    }

    public function promptForTool(ToolUseBlock $toolUse): string
    {
        return sprintf(
            'Tool "%s" requires human approval. Input: %s',
            $toolUse->name,
            Json::stringify($toolUse->input),
        );
    }

    public function requiresApproval(Agent $agent, string $toolName): bool
    {
        if ($this->matchesAnyNegatedPattern($toolName)) {
            return true;
        }

        if ($this->enableTrust && $this->isTrusted($agent, $toolName)) {
            return false;
        }

        return !$this->matchesAnyAllowedPattern($toolName);
    }

    public function approves(mixed $response): bool
    {
        if ($this->evaluate instanceof Closure) {
            return (bool) ($this->evaluate)($response);
        }

        if (is_bool($response)) {
            return $response;
        }

        if (is_string($response)) {
            return in_array(strtolower(trim($response)), ["y", "yes"], true);
        }

        return false;
    }

    public function trusts(mixed $response): bool
    {
        if (!$this->enableTrust) {
            return false;
        }

        if ($this->evaluateTrust instanceof Closure) {
            return (bool) ($this->evaluateTrust)($response);
        }

        if (!is_string($response)) {
            return false;
        }

        return in_array(strtolower(trim($response)), ["t", "trust"], true);
    }

    /** @return list<string> */
    public function trustedTools(Agent $agent): array
    {
        $trustedTools = $agent->appState->get($this->trustStateKey, []);
        if (!is_array($trustedTools)) {
            return [];
        }

        return array_values(
            array_filter(
                array_map(
                    static fn(mixed $toolName): string => is_string($toolName)
                        ? $toolName
                        : "",
                    $trustedTools,
                ),
                static fn(string $toolName): bool => $toolName !== "",
            ),
        );
    }

    /**
     * @param array<mixed> $allowedTools
     * @return list<string>
     */
    private function normalizeAllowedTools(array $allowedTools): array
    {
        $normalized = [];
        foreach ($allowedTools as $allowedTool) {
            if (!is_string($allowedTool)) {
                throw new \InvalidArgumentException(
                    "Allowed tool patterns must be strings.",
                );
            }

            $pattern = trim($allowedTool);
            if ($pattern === "" || $pattern === "!") {
                throw new \InvalidArgumentException(
                    "Allowed tool patterns cannot be empty.",
                );
            }

            $normalized[] = $pattern;
        }

        return $normalized;
    }

    private function evaluateAndMaybeTrust(
        Agent $agent,
        string $toolName,
        mixed $response,
    ): bool {
        if (!$this->matchesAnyNegatedPattern($toolName) && $this->trusts($response)) {
            $this->trustTool($agent, $toolName);
            return true;
        }

        return $this->approves($response);
    }

    private function isTrusted(Agent $agent, string $toolName): bool
    {
        return in_array($toolName, $this->trustedTools($agent), true);
    }

    /** @return (Closure(string): mixed)|null */
    private static function resolveAsk(string|callable|null $ask, bool $enableTrust): ?Closure
    {
        if ($ask === 'stdio') {
            return static function (string $prompt) use ($enableTrust): ?string {
                fwrite(STDOUT, $prompt . ($enableTrust ? ' [y/N/t] ' : ' [y/N] '));
                $response = fgets(STDIN);

                return $response === false ? null : trim($response);
            };
        }
        if ($ask !== null && !is_callable($ask)) {
            throw new \InvalidArgumentException('An inline approval source must be callable or stdio.');
        }

        return $ask === null ? null : Closure::fromCallable($ask);
    }

    private function trustTool(Agent $agent, string $toolName): void
    {
        $trustedTools = $this->trustedTools($agent);
        if (!in_array($toolName, $trustedTools, true)) {
            $trustedTools[] = $toolName;
        }

        $agent->appState->set(
            $this->trustStateKey,
            array_values($trustedTools),
        );
    }

    private function matchesAnyNegatedPattern(string $toolName): bool
    {
        foreach ($this->allowedTools as $pattern) {
            if (!str_starts_with($pattern, "!")) {
                continue;
            }

            if ($this->matchesPattern(substr($pattern, 1), $toolName)) {
                return true;
            }
        }

        return false;
    }

    private function matchesAnyAllowedPattern(string $toolName): bool
    {
        foreach ($this->allowedTools as $pattern) {
            if (str_starts_with($pattern, "!")) {
                continue;
            }

            if ($this->matchesPattern($pattern, $toolName)) {
                return true;
            }
        }

        return false;
    }

    private function matchesPattern(string $pattern, string $toolName): bool
    {
        if ($pattern === "*") {
            return true;
        }

        $regex =
            "/^" . str_replace("\\*", ".*", preg_quote($pattern, "/")) . "$/";

        return preg_match($regex, $toolName) === 1;
    }

    /** @return array{found: bool, value: mixed} */
    private function responseFor(Agent $agent, string $interruptId): array
    {
        foreach ($agent->interrupts() as $interrupt) {
            if ($interrupt->id !== $interruptId) {
                continue;
            }

            return ["found" => true, "value" => $interrupt->response];
        }

        return ["found" => false, "value" => null];
    }

    private function interruptIdFor(ToolUseBlock $toolUse): string
    {
        return sprintf("hitl-%s", $toolUse->toolUseId);
    }

    private function deniedMessage(string $toolName): string
    {
        return sprintf('Human approval denied for tool "%s".', $toolName);
    }

    private function sanitizeName(string $name): string
    {
        $sanitized = preg_replace("/[^A-Za-z0-9_.-]/", "_", $name);

        return $sanitized === null || $sanitized === "" ? "tool" : $sanitized;
    }
}
