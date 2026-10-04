<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Support\Json;

/**
 * Model that plays the goal plugin's judge agent.
 *
 * Each script entry is a verdict: an array is emitted as a structured_output tool call (pass
 * `['passed' => 'yes']` to force a schema violation), while null makes the judge answer in prose
 * instead of structured output. The last entry repeats once the script runs out. The prompts and
 * system prompts the judge was handed are recorded so tests can assert on the upstream shape.
 */
final class JudgeScriptedModel extends Model
{
    /** @var list<string> */
    public array $prompts = [];

    /** @var list<string> */
    public array $systemPrompts = [];

    public int $calls = 0;

    /** @var list<array<string, mixed>|null> */
    private array $verdicts;

    /** @param list<array<string, mixed>|null> $verdicts */
    public function __construct(array $verdicts)
    {
        parent::__construct(["modelId" => "judge-scripted"]);
        $this->verdicts = $verdicts;
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(array $messages, ?StreamOptions $options = null): iterable
    {
        $lastIndex = count($this->verdicts) - 1;
        $verdict = array_key_exists($this->calls, $this->verdicts)
            ? $this->verdicts[$this->calls]
            : ($lastIndex >= 0 ? $this->verdicts[$lastIndex] : ['passed' => true]);
        $this->calls++;

        $prompt = $messages[count($messages) - 1] ?? null;
        $this->prompts[] = $prompt instanceof Message ? $prompt->text() : '';
        $systemPrompt = $options?->systemPrompt;
        $this->systemPrompts[] = is_string($systemPrompt) ? $systemPrompt : '';

        if ($verdict === null) {
            yield from Events::text('the response looks fine to me');

            return;
        }

        yield from Events::toolUse('structured_output', 'judge-1', Json::encode($verdict));
    }
}
