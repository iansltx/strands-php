<?php

declare(strict_types=1);

namespace Strands\Decisions;

use Psr\Http\Message\ResponseInterface;
use Strands\Agent\CancellationSignal;
use Strands\Exceptions\ContextWindowOverflowError;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelThrottledError;
use Strands\Messages\AudioBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\GuardContentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\VideoBlock;
use Strands\Models\Usage;
use Strands\Support\Json;
use Strands\Telemetry\Telemetry;

/** @internal Shared request and probability decoding for System One decision providers. */
abstract class SystemOneDecisionModel extends DecisionModel
{
    private const float PROBABILITY_TOLERANCE = 1e-6;

    public function __construct(
        private readonly string $providerName,
        private readonly ?string $modelId,
        private readonly float $defaultMinConfidence,
        private readonly ?int $maxQuestions,
        ?Telemetry $telemetry = null,
    ) {
        parent::__construct($telemetry);
        if (!is_finite($defaultMinConfidence) || $defaultMinConfidence < 0.0 || $defaultMinConfidence > 1.0) {
            throw new \InvalidArgumentException('Default minimum confidence must be between 0 and 1.');
        }
    }

    final protected function decide(string|array $state, array $questions, ?CancellationSignal $cancellationSignal): DecisionResult
    {
        if ($this->maxQuestions !== null && count($questions) > $this->maxQuestions) {
            throw new \InvalidArgumentException($this->providerName . ' accepts at most ' . $this->maxQuestions . ' questions.');
        }
        $wireQuestions = [];
        foreach ($questions as $id => $question) {
            if ($question->choices === 'boolean') {
                $wireQuestions[$id] = ['type' => 'noul', 'instructions' => $question->question];
                continue;
            }
            if (count($question->choices) > 255) {
                throw new \InvalidArgumentException(sprintf('Question "%s" has more than 255 choices.', $id));
            }
            $wireQuestions[$id] = [
                'type' => 'choice', 'instructions' => $question->question, 'criteria' => (object) array_fill_keys($question->choices, null),
            ];
        }
        $body = Json::encode(Json::omitNull(['state' => self::state($state), 'model' => $this->modelId, 'questions' => (object) $wireQuestions]));
        $started = hrtime(true);
        $response = $this->request($body, $cancellationSignal);
        $text = (string) $response->getBody();
        $latency = (hrtime(true) - $started) / 1e6;
        self::checkCancellation($cancellationSignal);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw $this->httpError($status, $text);
        }
        try {
            $payload = self::record(json_decode($text, flags: JSON_THROW_ON_ERROR), 'Decision provider response');
        } catch (\JsonException $error) {
            throw new ModelException('The decision provider returned invalid JSON.', previous: $error);
        }
        $model = $payload->model ?? null;
        if (!is_string($model) || trim($model) === '') {
            throw new ModelException('The decision provider omitted its model identifier.');
        }
        $rawAnswers = (array) self::record($payload->answers ?? null, 'Decision provider answers');
        $answers = $confidence = $probabilities = [];
        foreach ($questions as $id => $question) {
            $raw = self::record($rawAnswers[$id] ?? null, sprintf('Answer for question "%s"', $id));
            [$answer, $distribution, $score] = self::parseAnswer($raw, $question, $id);
            $minimum = $question->minConfidence ?? $this->defaultMinConfidence;
            $answers[$id] = $question->uncertainty && $score < $minimum ? new Uncertain() : $answer;
            $confidence[$id] = $score;
            $probabilities[$id] = $distribution;
        }

        return new DecisionResult($answers, new DecisionMetadata($latency, $this->providerName, $model, $probabilities, $confidence), self::usage($payload->usage ?? null));
    }

    abstract protected function request(string $body, ?CancellationSignal $cancellationSignal): ResponseInterface;

    protected function httpError(int $status, string $body): ModelException
    {
        $payload = json_decode($body);
        $detail = $body;
        if ($payload instanceof \stdClass) {
            $detail = $payload->error ?? $payload->message ?? $payload->Message ?? $payload->detail ?? '';
            if ($detail instanceof \stdClass) {
                $detail = $detail->message ?? $detail->error_type ?? '';
            }
            $detail = is_string($detail) ? $detail : '';
        }
        $message = sprintf('%s decision request failed with HTTP %d%s.', $this->providerName, $status, $detail === '' ? '' : ': ' . substr($detail, 0, 4096));
        $original = $payload instanceof \stdClass ? ($payload->OriginalStatusCode ?? null) : null;

        return match (is_int($original) && $status === 424 ? $original : $status) {
            413 => new ContextWindowOverflowError($message, $status),
            429, 503, 529 => new ModelThrottledError($message, $status),
            default => new ModelException($message, $status),
        };
    }

    /**
     * @param string|list<ContentBlock>|list<Message> $state
     * @return string|list<array<string, mixed>>
     */
    private static function state(string|array $state): string|array
    {
        if (is_string($state) || $state === []) {
            return $state;
        }
        $messages = self::messages($state);
        if ($state[0] instanceof Message) {
            return array_map(static fn (Message $message): array => [
                'role' => $message->role->value, 'content' => array_map(self::block(...), $message->content),
            ], $messages);
        }

        return array_map(self::block(...), $messages[0]->content);
    }

    /** @return array<string, mixed> */
    private static function block(ContentBlock $block): array
    {
        if ($block instanceof ToolResultBlock) {
            foreach ($block->content as $item) {
                self::block($item);
            }
        }
        if (
            (($block instanceof AudioBlock || $block instanceof DocumentBlock || $block instanceof ImageBlock || $block instanceof VideoBlock) && isset($block->source['bytes']))
            || ($block instanceof GuardContentBlock && $block->image !== null)
        ) {
            throw new \InvalidArgumentException('System One decision providers do not accept binary content.');
        }

        return $block->toArray();
    }

    /** @return array{bool|string, array<array-key, float>, float} */
    private static function parseAnswer(\stdClass $raw, Question $question, string|int $id): array
    {
        if ($question->choices === 'boolean') {
            if (($raw->type ?? null) !== 'noul') {
                throw new ModelException(sprintf('Boolean answer for "%s" must have type noul.', $id));
            }
            $probability = self::probability($raw->noul ?? null, $id);

            return [$probability >= 0.5, ['true' => $probability, 'false' => 1.0 - $probability], abs(2 * $probability - 1)];
        }
        $choice = $raw->choice ?? null;
        if (($raw->type ?? null) !== 'choice' || !is_string($choice) || !in_array($choice, $question->choices, true)) {
            throw new ModelException(sprintf('Invalid selected choice for question "%s".', $id));
        }
        $values = (array) self::record($raw->probabilities ?? null, 'Choice probabilities');
        if (count($values) !== count($question->choices)) {
            throw new ModelException(sprintf('The probabilities for "%s" must contain exactly the choices.', $id));
        }
        $distribution = [];
        foreach ($question->choices as $option) {
            $distribution[$option] = self::probability($values[$option] ?? null, $id);
        }
        $tolerance = self::PROBABILITY_TOLERANCE;
        if (array_all($distribution, static fn (float $value): bool => abs($value * 1e4 - round($value * 1e4)) < self::PROBABILITY_TOLERANCE)) {
            $tolerance += count($distribution) * 5e-5;
        }
        if (abs(array_sum($distribution) - 1.0) > $tolerance || $distribution[$choice] + self::PROBABILITY_TOLERANCE < max($distribution)) {
            throw new ModelException(sprintf('Invalid probability distribution or selected choice for "%s".', $id));
        }

        return [$choice, $distribution, self::probability($raw->confidence ?? null, $id)];
    }

    private static function record(mixed $value, string $name): \stdClass
    {
        if (!$value instanceof \stdClass) {
            throw new ModelException($name . ' must be an object.');
        }

        return $value;
    }

    private static function probability(mixed $value, string|int $id): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite($value) || $value < 0.0 || $value > 1.0) {
            throw new ModelException(sprintf('Probability for "%s" must be between 0 and 1.', $id));
        }

        return $value;
    }

    private static function usage(mixed $value): ?Usage
    {
        if ($value === null) {
            return null;
        }
        $usage = self::record($value, 'Decision provider usage');
        $input = $usage->input_tokens ?? null;
        $output = $usage->output_tokens ?? null;

        return is_int($input) && $input >= 0 && is_int($output) && $output >= 0 && $input <= PHP_INT_MAX - $output
            ? new Usage($input, $output) : null;
    }
}
