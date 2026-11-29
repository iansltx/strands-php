<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Messages\ContentBlock;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\Message;
use Strands\Messages\ToolResultBlock;
use Strands\Messages\ToolUseBlock;
use Strands\Models\StructuredOutputRequest;
use Strands\Support\Json;
use Strands\Tools\Tool;
use Strands\Tools\ToolChoice;
use Strands\Types\SnapshotException;

final readonly class PendingInvocation
{
    /**
     * @param string|ContentBlock|list<ContentBlock|array<string, mixed>>|array{checkpointResume: array<string, mixed>}|null $input
     * @param array<string, mixed> $invocationState
     * @param StructuredOutputRequest|null $structuredOutputRequest
     * @param list<ToolResultBlock> $toolResults
     * @param list<ToolUseBlock> $remainingToolUses
     * @param PendingInvocation|null $resumedFrom For the `agent_stream` stage: the invocation this
     *   one is replaying. An agent-stream middleware interrupt halts a whole pass, so resuming it
     *   means re-running that pass — either the resume-mode invocation that was in flight
     *   (`resumedFrom`) or the fresh-mode one rebuilt from `input`/`options` when there is none.
     * @param list<string>|null $requiredToolSignatures
     */
    public function __construct(
        public string $stage,
        public Snapshot $snapshot,
        public string|ContentBlock|array|null $input = null,
        public ?InvokeOptions $options = null,
        public array $invocationState = [],
        public int $iteration = 1,
        public ?StructuredOutputRequest $structuredOutputRequest = null,
        public ?Message $lastMessage = null,
        public mixed $structuredOutput = null,
        public array $toolResults = [],
        public array $remainingToolUses = [],
        public ?PendingInvocation $resumedFrom = null,
        public ?InvocationContext $invocationContext = null,
        public bool $structuredOutputRetry = false,
        private ?array $requiredToolSignatures = null,
    ) {
    }

    /**
     * @internal
     * @return array<string, mixed>|null
     */
    public function toArray(): ?array
    {
        $resumedFrom = $this->resumedFrom?->toArray();
        $schema = $this->options?->structuredOutputSchema;
        $tools = $this->options?->tools;
        $toolSignatures = $tools === null ? $this->requiredToolSignatures : self::toolSignatures($tools);
        if (
            ($tools !== null && $toolSignatures === null) || $this->structuredOutputRequest?->outputClass !== null ||
            (is_string($schema) && !str_starts_with(ltrim($schema), '{')) ||
            !self::isPortable($this->invocationState) || !self::isPortable($this->structuredOutput) ||
            ($this->resumedFrom !== null && $resumedFrom === null)
        ) {
            return null;
        }

        $input = $this->input;
        if ($input instanceof ContentBlock) {
            $input = [$input->toArray()];
        } elseif (is_array($input) && array_is_list($input)) {
            $input = array_map(static fn (ContentBlock|array $block): array => $block instanceof ContentBlock
                ? $block->toArray() : $block, $input);
        }

        return [
            'version' => 1,
            'stage' => $this->stage,
            'snapshot' => $this->snapshot->toDict(),
            'input' => $input,
            'options' => $this->options === null ? null : [
                'toolChoice' => $this->options->toolChoice?->type,
                'toolName' => $this->options->toolChoice?->name,
                'structuredOutputSchema' => $schema,
                'structuredOutputPrompt' => $this->options->structuredOutputPrompt,
                'useNativeStructuredOutput' => $this->options->useNativeStructuredOutput,
                'limits' => $this->options->limits === null ? null : get_object_vars($this->options->limits),
            ],
            'invocationState' => $this->invocationState,
            'iteration' => $this->iteration,
            'structuredOutputRequest' => $this->structuredOutputRequest?->toArray(),
            'lastMessage' => $this->lastMessage?->toArray(),
            'structuredOutput' => $this->structuredOutput,
            'toolResults' => array_map(static fn (ToolResultBlock $block): array => $block->toArray(), $this->toolResults),
            'remainingToolUses' => array_map(static fn (ToolUseBlock $block): array => $block->toArray(), $this->remainingToolUses),
            'resumedFrom' => $resumedFrom,
            'invocationContext' => $this->invocationContext?->exportState(),
            'structuredOutputRetry' => $this->structuredOutputRetry,
            'requiredToolSignatures' => $toolSignatures,
        ];
    }

    /**
     * @internal
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $stage = $data['stage'] ?? null;
        $snapshot = $data['snapshot'] ?? null;
        $iteration = $data['iteration'] ?? null;
        if (
            ($data['version'] ?? null) !== 1 || !is_string($stage) ||
            !in_array($stage, ['before_invocation', 'before_model_call', 'before_tool_call', 'agent_stream'], true) ||
            !is_array($snapshot) || !is_int($iteration) || $iteration < 1
        ) {
            throw new SnapshotException('Invalid pending invocation snapshot.');
        }

        /** @var array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>, tracking_id?: string}|null $lastMessage */
        $lastMessage = self::optionalArray($data['lastMessage'] ?? null);
        $options = self::optionalArray($data['options'] ?? null);
        $request = self::optionalArray($data['structuredOutputRequest'] ?? null);
        $resumedFrom = self::optionalArray($data['resumedFrom'] ?? null);
        $context = self::optionalArray($data['invocationContext'] ?? null);
        $toolSignatures = $data['requiredToolSignatures'] ?? null;
        if (
            $toolSignatures !== null && (!is_array($toolSignatures) || !array_is_list($toolSignatures) || !array_all(
                $toolSignatures,
                static fn (mixed $signature): bool => is_string($signature),
            ))
        ) {
            throw new SnapshotException('Invalid pending invocation tool signatures.');
        }

        return new self(
            stage: $stage,
            snapshot: Snapshot::fromDict($snapshot),
            input: self::restoreInput($data['input'] ?? null),
            options: $options === null ? null : self::restoreOptions($options),
            invocationState: self::optionalArray($data['invocationState'] ?? null) ?? [],
            iteration: $iteration,
            structuredOutputRequest: $request === null ? null : self::restoreRequest($request),
            lastMessage: $lastMessage === null ? null : Message::fromSavedArray($lastMessage),
            structuredOutput: $data['structuredOutput'] ?? null,
            toolResults: self::restoreToolBlocks($data['toolResults'] ?? [], ToolResultBlock::class),
            remainingToolUses: self::restoreToolBlocks($data['remainingToolUses'] ?? [], ToolUseBlock::class),
            resumedFrom: $resumedFrom === null ? null : self::fromArray($resumedFrom),
            invocationContext: $context === null ? null : InvocationContext::restoreState($context),
            structuredOutputRetry: ($data['structuredOutputRetry'] ?? false) === true,
            requiredToolSignatures: $toolSignatures,
        );
    }

    /**
     * @internal
     * @param list<Tool|callable|AgentBase|iterable<mixed>>|null $tools
     */
    public function bindRuntimeTools(?array $tools): self
    {
        if ($this->requiredToolSignatures !== null && ($tools === null || self::toolSignatures($tools) !== $this->requiredToolSignatures)) {
            throw new \InvalidArgumentException('Supply the original tool specifications to resume this interrupted invocation.');
        }
        $resumedFrom = $this->resumedFrom?->bindRuntimeTools($tools);
        if ($tools === null) {
            return $this;
        }

        return new self(...array_replace(get_object_vars($this), [
            'options' => new InvokeOptions(
                tools: $tools,
                toolChoice: $this->options?->toolChoice,
                structuredOutputSchema: $this->options?->structuredOutputSchema,
                invocationState: $this->invocationState,
                structuredOutputPrompt: $this->options?->structuredOutputPrompt,
                useNativeStructuredOutput: $this->options->useNativeStructuredOutput ?? true,
                limits: $this->options?->limits,
                cancellationSignal: $this->options?->cancellationSignal,
                idempotencyToken: $this->options?->idempotencyToken,
                invocationContext: $this->options?->invocationContext,
            ),
            'resumedFrom' => $resumedFrom,
            'requiredToolSignatures' => null,
        ]));
    }

    /**
     * @param list<mixed> $tools
     * @return list<string>|null
     */
    private static function toolSignatures(array $tools): ?array
    {
        $signatures = [];
        foreach ($tools as $tool) {
            if (!$tool instanceof Tool) {
                return null;
            }
            $signatures[] = hash('sha256', Json::encode($tool->spec()));
        }

        return $signatures;
    }

    /**
     * @template Block of ContentBlock
     * @param class-string<Block> $type
     * @return list<Block>
     */
    private static function restoreToolBlocks(mixed $data, string $type): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            throw new SnapshotException('Invalid pending invocation tool state.');
        }

        $blocks = [];
        foreach ($data as $item) {
            $block = ContentBlockFactory::fromArray(self::optionalArray($item) ?? []);
            if (!$block instanceof $type) {
                throw new SnapshotException('Unexpected content in pending invocation tool state.');
            }
            $blocks[] = $block;
        }

        return $blocks;
    }

    /** @return string|list<ContentBlock>|array{checkpointResume: array<string, mixed>}|null */
    private static function restoreInput(mixed $input): string|array|null
    {
        if ($input === null || is_string($input)) {
            return $input;
        }
        if (is_array($input) && array_is_list($input)) {
            return array_map(static fn (mixed $block): ContentBlock => ContentBlockFactory::fromSavedArray(
                self::optionalArray($block) ?? throw new SnapshotException('Invalid pending invocation content.'),
            ), $input);
        }
        if (is_array($input) && is_array($input['checkpointResume'] ?? null)) {
            return ['checkpointResume' => $input['checkpointResume']];
        }

        throw new SnapshotException('Invalid pending invocation input.');
    }

    /** @param array<string, mixed> $data */
    private static function restoreOptions(array $data): InvokeOptions
    {
        $toolChoice = match ($data['toolChoice'] ?? null) {
            null => null,
            'auto' => ToolChoice::auto(),
            'any' => ToolChoice::any(),
            'tool' => is_string($data['toolName'] ?? null) ? ToolChoice::tool($data['toolName'])
                : throw new SnapshotException('Invalid pending invocation tool name.'),
            default => throw new SnapshotException('Invalid pending invocation tool choice.'),
        };
        $schema = $data['structuredOutputSchema'] ?? null;
        if (
            $schema !== null && !is_array($schema) &&
            (!is_string($schema) || !str_starts_with(ltrim($schema), '{'))
        ) {
            throw new SnapshotException('Invalid pending invocation structured output schema.');
        }

        return new InvokeOptions(
            toolChoice: $toolChoice,
            structuredOutputSchema: $schema,
            structuredOutputPrompt: is_string($data['structuredOutputPrompt'] ?? null)
                ? $data['structuredOutputPrompt'] : null,
            useNativeStructuredOutput: ($data['useNativeStructuredOutput'] ?? true) === true,
            limits: InvocationContext::restoreLimits($data['limits'] ?? null),
        );
    }

    /** @param array<string, mixed> $data */
    private static function restoreRequest(array $data): StructuredOutputRequest
    {
        if (!is_string($data['name'] ?? null) || !is_array($data['schema'] ?? null)) {
            throw new SnapshotException('Invalid pending structured output request.');
        }

        return new StructuredOutputRequest(
            $data['name'],
            $data['schema'],
            prompt: is_string($data['prompt'] ?? null) ? $data['prompt'] : StructuredOutputRequest::DEFAULT_PROMPT,
            strict: ($data['strict'] ?? true) === true,
        );
    }

    /** @return array<string, mixed>|null */
    private static function optionalArray(mixed $value): ?array
    {
        if ($value !== null && !is_array($value)) {
            throw new SnapshotException('Invalid pending invocation field.');
        }

        return $value;
    }

    private static function isPortable(mixed $value, int $depth = 0): bool
    {
        if (!is_array($value)) {
            return $value === null || is_scalar($value);
        }
        if ($depth >= 64) {
            return false;
        }
        foreach ($value as $item) {
            if (!self::isPortable($item, $depth + 1)) {
                return false;
            }
        }

        return true;
    }
}
