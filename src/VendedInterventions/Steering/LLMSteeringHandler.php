<?php

declare(strict_types=1);

namespace Strands\VendedInterventions\Steering;

use Strands\Agent\Agent;
use Strands\Agent\AgentConfig;
use Strands\Agent\InvocationContext;
use Strands\Agent\InvokeOptions;
use Strands\Exceptions\StructuredOutputError;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Interventions\Confirm;
use Strands\Interventions\Guide;
use Strands\Interventions\InterventionHandler;
use Strands\Interventions\InterventionRegistry;
use Strands\Interventions\Proceed;
use Strands\Messages\CachePointBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\Model;
use Strands\Support\Json;
use Strands\VendedPlugins\SteeringContext;
use Strands\VendedPlugins\SteeringContextProvider;
use Strands\VendedPlugins\SteeringLedgerProvider;

/** Evaluates a tool call against the agent's steering context using a structured model response. */
class LLMSteeringHandler extends InterventionHandler
{
    private const array DECISION = [
        'title' => 'LLMSteering',
        'type' => 'object',
        'properties' => [
            'type' => ['type' => 'string', 'enum' => ['proceed', 'guide', 'confirm']],
            'reason' => ['type' => 'string'],
        ],
        'required' => ['type', 'reason'],
        'additionalProperties' => false,
    ];

    /** @var \WeakMap<Agent, SteeringContext> */
    private readonly \WeakMap $contexts;

    /** @var list<SteeringContextProvider> */
    private readonly array $contextProviders;

    /** @var \Closure(SteeringContext, ToolUseBlock): (string|list<ContentBlock>) */
    private readonly \Closure $promptBuilder;

    /**
     * @param string|list<ContentBlock> $systemPrompt
     * @param (callable(SteeringContext, ToolUseBlock): (string|list<ContentBlock>))|null $promptBuilder
     * @param list<SteeringContextProvider>|null $contextProviders Null enables the default tool ledger.
     */
    public function __construct(
        private readonly string|array $systemPrompt,
        private readonly ?Model $model = null,
        ?callable $promptBuilder = null,
        ?array $contextProviders = null,
        private readonly string $name = 'strands:llm-steering-handler',
    ) {
        if ($this->name === '') {
            throw new \InvalidArgumentException('Steering handler name must not be empty.');
        }
        $this->contexts = new \WeakMap();
        $this->contextProviders = $contextProviders ?? [new SteeringLedgerProvider(maxEntries: 100)];
        $this->promptBuilder = $promptBuilder === null ? self::prompt(...) : \Closure::fromCallable($promptBuilder);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function observeAgent(Agent $agent): void
    {
        if (isset($this->contexts[$agent])) {
            return;
        }
        $context = $this->contexts[$agent] = new SteeringContext();
        foreach ($this->contextProviders as $provider) {
            foreach ($provider->contextCallbacks() as $callback) {
                $agent->addHook($callback->eventClass, static fn (object $event) => $callback($event, $context));
            }
        }
    }

    public function beforeToolCall(BeforeToolCallEvent $event): Proceed|Guide|Confirm
    {
        $confirmation = InterventionRegistry::confirmationFor($event, $this->name);
        if ($confirmation !== null && is_string($confirmation->reason)) {
            return new Confirm($confirmation->reason, reason: $confirmation->reason);
        }

        $context = $this->contexts[$event->agent] ?? new SteeringContext();
        $evaluator = new Agent(new AgentConfig(
            model: $this->model ?? $event->agent->auxModel(),
            systemPrompt: $this->systemPrompt,
            name: 'Steering evaluator',
        ));
        $result = $evaluator->invoke(($this->promptBuilder)($context, $event->toolUse), new InvokeOptions(
            structuredOutputSchema: self::DECISION,
            cancellationSignal: $event->cancellationSignal,
            invocationContext: InvocationContext::auxiliary($event->invocationContext),
        ));
        if ($result->cancelSignalSet) {
            return new Proceed();
        }
        $decision = $result->structuredOutput;
        if (!is_array($decision) || !is_string($decision['reason'] ?? null)) {
            throw new StructuredOutputError('The steering evaluator did not return a decision with a reason.');
        }
        $reason = $decision['reason'];

        return match ($decision['type'] ?? null) {
            'proceed' => new Proceed($reason),
            'guide' => new Guide($reason),
            'confirm' => new Confirm($reason, reason: $reason),
            default => throw new StructuredOutputError('The steering evaluator returned an invalid decision.'),
        };
    }

    /** @return list<ContentBlock> */
    private static function prompt(SteeringContext $context, ToolUseBlock $tool): array
    {
        $instructions = <<<'PROMPT'
            # Steering evaluation

            Review the proposed tool call using the supplied context and the system prompt. Look for patterns in
            earlier outcomes, repeated attempts, and other recorded activity. Base your decision on that evidence.
            A pending entry matching this tool use ID describes the call being evaluated.

            Choose proceed for routine execution, guide to give the agent actionable feedback, or confirm when
            human input is needed. State the reason for your choice. The agent will see your feedback.
            PROMPT;
        $dynamic = "# Context\n\n" . Json::encode((object) $context->all()) . "\n\n# Proposed tool call\n\n" . Json::encode($tool);

        return [new TextBlock($instructions), new CachePointBlock(), new TextBlock($dynamic)];
    }
}
