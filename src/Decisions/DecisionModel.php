<?php

declare(strict_types=1);

namespace Strands\Decisions;

use Strands\Agent\CancellationSignal;
use Strands\Agent\InvocationContext;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\StructuredOutputError;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Support\Json;
use Strands\Telemetry\Telemetry;

abstract class DecisionModel
{
    public function __construct(private readonly ?Telemetry $telemetry = null)
    {
    }

    /**
     * Ask closed questions about text, multimodal content, or a conversation.
     * Reported tokens join the supplied invocation without consuming one of its turns.
     *
     * @param string|list<ContentBlock>|list<Message> $state
     * @param array<array-key, Question> $questions
     */
    final public function ask(
        string|array $state,
        array $questions,
        ?InvocationContext $invocationContext = null,
        ?CancellationSignal $cancellationSignal = null,
    ): DecisionResult {
        if ($questions === []) {
            throw new \InvalidArgumentException('A decision requires at least one question.');
        }
        foreach ($questions as $id => $question) {
            if (!$question instanceof Question) {
                throw new \InvalidArgumentException(sprintf('Question "%s" must be a Question instance.', $id));
            }
        }
        $telemetry = $this->telemetry ?? Telemetry::current();
        $span = $telemetry->config->enabled ? $telemetry->startSpan('decision', [
            'gen_ai.operation.name' => 'decision',
            'gen_ai.decision.questions' => Json::encode(array_keys($questions)),
        ]) : null;
        $scope = $span?->activate();
        try {
            self::checkCancellation($cancellationSignal);
            $result = $this->decide($state, $questions, $cancellationSignal);
            if ($result->usage !== null) {
                $invocationContext?->recordUsage($result->usage, $result->metadata->providerName, $result->metadata->modelId);
                $span?->setAttribute('gen_ai.usage.input_tokens', $result->usage->inputTokens);
                $span?->setAttribute('gen_ai.usage.output_tokens', $result->usage->outputTokens);
            }
            foreach ($questions as $id => $question) {
                $answer = $result->answers[$id] ?? null;
                if ($answer === null || !$question->accepts($answer)) {
                    throw new StructuredOutputError(sprintf('Invalid or missing answer for question "%s".', $id));
                }
            }
            self::checkCancellation($cancellationSignal);
            $span?->setAttribute('gen_ai.decision.latency_ms', $result->metadata->latencyMs);
            $span?->setAttribute('gen_ai.decision.answers', $telemetry->config->redact(
                'gen_ai.decision.answers',
                Json::encode((object) $result->answers),
            ));

            return $result;
        } catch (\Throwable $error) {
            $span?->recordException($error);
            throw $error;
        } finally {
            $scope?->detach();
            $span?->end();
        }
    }

    /**
     * @param string|list<ContentBlock>|list<Message> $state
     * @param non-empty-array<array-key, Question> $questions
     */
    abstract protected function decide(string|array $state, array $questions, ?CancellationSignal $cancellationSignal): DecisionResult;

    protected static function checkCancellation(?CancellationSignal $signal): void
    {
        if ($signal?->isCancelled()) {
            throw new ModelException('The decision was cancelled.');
        }
    }

    /**
     * @param string|list<ContentBlock>|list<Message> $state
     * @return list<Message>
     */
    protected static function messages(string|array $state): array
    {
        if (is_string($state)) {
            return [Message::user($state)];
        }

        if ($state === []) {
            return [];
        }
        $messages = [];
        $blocks = [];
        foreach ($state as $entry) {
            if ($entry instanceof Message) {
                $messages[] = $entry;
            } else {
                $blocks[] = $entry;
            }
        }
        if ($messages !== [] && $blocks !== []) {
            throw new \InvalidArgumentException('Supply messages or content blocks as one list.');
        }

        return $messages !== [] ? $messages : [Message::user($blocks)];
    }
}
