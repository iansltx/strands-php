<?php

declare(strict_types=1);

namespace Strands\VendedPlugins\CostEstimator;

use Generator;
use Strands\Agent\Agent;
use Strands\Agent\AgentEvent;
use Strands\Agent\AgentResult;
use Strands\Agent\InvocationContext;
use Strands\Agent\ModelUsage;
use Strands\Middleware\InvokeModelContext;
use Strands\Middleware\MiddlewareStages;
use Strands\Models\Model;
use Strands\Models\StreamResult;
use Strands\Models\Usage;
use Strands\MultiAgent\GraphRunResult;
use Strands\MultiAgent\MultiAgentRunResult;
use Strands\MultiAgent\SwarmResult;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;

/** Estimates requests at standard USD list rates and emits the running estimate after each model call. */
final class GenAIPricesEstimator implements Plugin, RuntimePlugin
{
    /** @var array<string, ModelPrice> */
    private array $prices = [];

    /** @param iterable<ModelPrice> $prices */
    public function __construct(iterable $prices = [])
    {
        foreach ($prices as $price) {
            $key = serialize([$price->providerName, $price->modelId]);
            if (isset($this->prices[$key])) {
                throw new \InvalidArgumentException('Two rates target the same provider and model: ' . $price->modelId);
            }
            $this->prices[$key] = $price;
        }
    }

    public function name(): string
    {
        return 'strands:genai-prices-estimator';
    }

    public function decorateModel(Model $model): Model
    {
        return $model;
    }

    public function initialize(Agent $agent): void
    {
        $agent->addMiddleware(MiddlewareStages::invokeModel(), $this->emitEstimate(...));
    }

    /** @param AgentResult|MultiAgentRunResult|InvocationContext|iterable<ModelUsage> $request */
    public function estimate(AgentResult|MultiAgentRunResult|InvocationContext|iterable $request): CostEstimate
    {
        if ($request instanceof AgentResult || $request instanceof GraphRunResult || $request instanceof SwarmResult) {
            return $request->invocationContext === null
                ? new CostEstimate(null, []) : $this->estimate($request->invocationContext);
        }
        if ($request instanceof MultiAgentRunResult) {
            return new CostEstimate(null, []);
        }

        $records = $request instanceof InvocationContext ? $request->usageByModel() : $request;
        $models = [];
        $total = 0.0;
        foreach ($records as $usage) {
            if (!$usage instanceof ModelUsage) {
                throw new \TypeError('Cost estimates require an iterable of model usage records.');
            }
            $model = $this->estimateModel($usage);
            $models[] = $model;
            $total = $total === null || $model->costUsd === null ? null : $total + $model->costUsd;
        }

        return new CostEstimate($total, $models);
    }

    /**
     * @param callable(InvokeModelContext): Generator<int, object, mixed, StreamResult> $next
     * @return Generator<int, object, mixed, StreamResult>
     */
    private function emitEstimate(InvokeModelContext $context, callable $next): Generator
    {
        $result = yield from $next($context);
        if ($context->invocationContext === null) {
            return $result;
        }

        try {
            $call = $this->estimateModel(new ModelUsage(
                $context->model->providerName(),
                $context->model->modelId(),
                $result->metadata->usage ?? new Usage(),
            ));
            $event = new CostEstimateEvent($this->estimate($context->invocationContext), $call);
        } catch (\Throwable $error) {
            error_log('Cost estimate unavailable for model call: ' . $error->getMessage());
            return $result;
        }

        yield new AgentEvent('cost_estimate', $event);

        return $result;
    }

    private function estimateModel(ModelUsage $record): ModelCostEstimate
    {
        [$price, $source] = $this->findPrice($record->providerName, $record->modelId);
        $usage = $record->usage;
        $cost = null;
        if ($price !== null) {
            $read = $usage->cacheReadInputTokens ?? 0;
            $write = $usage->cacheWriteInputTokens ?? 0;
            $input = $usage->inputTokens;
            if ($input + $usage->outputTokens === $usage->totalTokens()) {
                $input = max(0, $input - $read - $write);
            }
            $cost = ($input * $price->inputPerMillion
                + $usage->outputTokens * $price->outputPerMillion
                + $read * ($price->cacheReadPerMillion ?? $price->inputPerMillion)
                + $write * ($price->cacheWritePerMillion ?? $price->inputPerMillion)) / 1_000_000;
        }

        return new ModelCostEstimate($record->providerName, $record->modelId, $usage, $cost, $price, $source);
    }

    /** @return array{?ModelPrice, ?string} */
    private function findPrice(?string $providerName, ?string $modelId): array
    {
        if ($modelId === null || $modelId === '') {
            return [null, null];
        }
        $override = $this->prices[serialize([$providerName, $modelId])] ?? $this->prices[serialize([null, $modelId])] ?? null;

        return $override === null ? PriceCatalog::find($providerName, $modelId) : [$override, 'user'];
    }
}
