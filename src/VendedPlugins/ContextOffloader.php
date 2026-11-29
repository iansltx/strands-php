<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Amp\Future;
use Strands\Agent\Agent;
use Strands\Agent\LocalAgent;
use Strands\ContextManager\StashSearch;
use Strands\ContextManager\TruncateMethod;
use Strands\Exceptions\ToolException;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\OffloadedBlock;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\Model;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;
use Strands\Storage\LocalFileStorage;
use Strands\Storage\NamespacedStorage;
use Strands\Storage\Storage;
use Strands\Support\Json;
use Strands\Tools\AgentTool;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolName;
use Strands\Tools\ToolProvider;
use Strands\Tools\ToolRegistry;

final readonly class ContextOffloader implements
    Plugin,
    RuntimePlugin,
    ToolProvider
{
    private OffloadedContentStore $standaloneStore;

    /** @var \WeakMap<LocalAgent, OffloadedContentStore> */
    private \WeakMap $agentStores;

    /** @var \WeakMap<LocalAgent, array<string, int>> */
    private \WeakMap $lastAccessed;

    /** @var (\Closure(string, int): (bool|Future<bool>))|null */
    private ?\Closure $offloadPredicate;

    /** @param (callable(string, int): (bool|Future<bool>))|null $shouldOffload */
    public function __construct(
        private OffloadedContentStore|Storage|null $store = null,
        private int $maxResultTokens = 2_500,
        private int $previewTokens = 1_000,
        private bool $includeRetrievalTool = true,
        private string $retrievalToolName = "retrieve_offloaded_content",
        private string $pluginName = "context_offloader",
        ?callable $shouldOffload = null,
        private ?int $evictAfterCycles = 20,
    ) {
        $this->standaloneStore = $store instanceof Storage
            ? new StorageOffloadedContentStore(self::namespace($store))
            : ($store ?? new InMemoryOffloadedContentStore());
        $this->agentStores = new \WeakMap();
        $this->lastAccessed = new \WeakMap();
        $this->offloadPredicate = $shouldOffload === null ? null : \Closure::fromCallable($shouldOffload);
        if ($this->maxResultTokens <= 0) {
            throw new \InvalidArgumentException(
                "maxResultTokens must be positive.",
            );
        }

        if ($this->previewTokens < 0) {
            throw new \InvalidArgumentException(
                "previewTokens must be non-negative.",
            );
        }

        if ($this->previewTokens >= $this->maxResultTokens) {
            throw new \InvalidArgumentException(
                "previewTokens must be less than maxResultTokens.",
            );
        }

        if ($this->pluginName === "") {
            throw new \InvalidArgumentException("Plugin name cannot be empty.");
        }
        if ($this->evictAfterCycles !== null && $this->evictAfterCycles < 1) {
            throw new \InvalidArgumentException('evictAfterCycles must be positive or null.');
        }

        ToolName::assertValid($this->retrievalToolName);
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
        $store = $this->store ?? $agent->storage();
        if ($store instanceof LocalFileStorage || $store instanceof NamespacedStorage) {
            $store = $store->forSandbox($agent->sandbox());
        }
        $this->agentStores->offsetSet($agent, $store instanceof Storage
            ? new StorageOffloadedContentStore(self::namespace($store)) : $store);
        $this->register($agent->toolRegistry());
        $agent->addHook(AfterToolCallEvent::class, $this->afterToolCall(...), order: 70);
        $agent->addHook(BeforeModelCallEvent::class, $this->evict(...));
    }

    private static function namespace(Storage $store): Storage
    {
        return $store instanceof NamespacedStorage ? $store : $store->namespace('offloader');
    }

    private function afterToolCall(AfterToolCallEvent $event): void
    {
        if (
            $event->retry || $event->cancelMessage !== null
            || $event->selectedTool instanceof ContextOffloadingTool
            || ($event->selectedTool instanceof AgentTool && $event->selectedTool->delegate)
            || ($this->includeRetrievalTool && $event->toolUse->name === $this->retrievalToolName)
        ) {
            return;
        }
        try {
            $tokens = $this->countResultTokens($event->result, $event->agent->model());
            if ($tokens > $this->maxResultTokens && $this->permitsOffloading($event->toolUse->name, $tokens)) {
                $event->result = $this->offloadWithTokenCount($event->result, $tokens, $event->agent);
            }
        } catch (\Throwable) {
            // A storage or token-counting failure leaves the original result available.
        }
    }

    private function evict(BeforeModelCallEvent $event): void
    {
        $agent = $event->agent;
        if ($this->evictAfterCycles === null || !isset($this->lastAccessed[$agent])) {
            return;
        }
        $threshold = $agent->eventLoopMetrics()->cycleCount - $this->evictAfterCycles;
        foreach ($this->lastAccessed[$agent] as $reference => $cycle) {
            if ($cycle >= $threshold || ($this->lastAccessed[$agent][$reference] ?? null) !== $cycle) {
                continue;
            }
            try {
                $this->agentStores[$agent]->remove($reference);
                $accessed = $this->lastAccessed[$agent];
                unset($accessed[$reference]);
                $this->lastAccessed->offsetSet($agent, $accessed);
            } catch (\Throwable) {
                // Keep tracking failed deletions so a later cycle can retry them.
            }
        }
    }

    /** @param list<string> $references */
    private function track(LocalAgent $agent, OffloadedContentStore $store, array $references): void
    {
        if (
            $this->evictAfterCycles === null || !isset($this->agentStores[$agent])
            || (!$store instanceof StorageOffloadedContentStore && !$store instanceof InMemoryOffloadedContentStore)
        ) {
            return;
        }
        $cycle = $agent->eventLoopMetrics()->cycleCount;
        $lastAccessed = $this->lastAccessed[$agent] ?? [];
        foreach ($references as $reference) {
            $lastAccessed[$reference] = $cycle;
        }
        $this->lastAccessed->offsetSet($agent, $lastAccessed);
    }

    /** @return list<Tool> */
    public function tools(): array
    {
        if (!$this->includeRetrievalTool) {
            return [];
        }

        return [$this->retrievalTool()];
    }

    public function register(ToolRegistry $registry): ToolRegistry
    {
        foreach ($this->tools() as $tool) {
            $registry->add($tool);
        }

        return $registry;
    }

    public function maybeOffload(
        ToolResultBlock $result,
        Model $model,
        string $toolName = '',
    ): ToolResultBlock {
        $tokenCount = $this->countResultTokens($result, $model);
        if ($tokenCount <= $this->maxResultTokens) {
            return $result;
        }

        if (!$this->permitsOffloading($toolName, $tokenCount)) {
            return $result;
        }

        return $this->offloadWithTokenCount($result, $tokenCount);
    }

    public function offload(ToolResultBlock $result): ToolResultBlock
    {
        return $this->offloadWithTokenCount($result, null);
    }

    public function retrieve(string $reference, ?LocalAgent $agent = null): ?OffloadedContent
    {
        $store = $agent === null ? $this->standaloneStore : ($this->agentStores[$agent] ?? $this->standaloneStore);
        $content = $store->get($reference);
        if ($content !== null && $agent !== null) {
            $this->track($agent, $store, [$reference]);
        }

        return $content;
    }

    public function shouldOffload(ToolResultBlock $result, Model $model, string $toolName = ''): bool
    {
        $count = $this->countResultTokens($result, $model);

        return $count > $this->maxResultTokens && $this->permitsOffloading($toolName, $count);
    }

    private function permitsOffloading(string $toolName, int $tokenCount): bool
    {
        if ($this->offloadPredicate === null) {
            return true;
        }
        try {
            $verdict = ($this->offloadPredicate)($toolName, $tokenCount);

            return $verdict instanceof Future ? $verdict->await() : $verdict;
        } catch (\Throwable) {
            return true;
        }
    }

    private function retrievalTool(): Tool
    {
        return new FunctionTool(
            $this->retrievalToolName,
            "Retrieve content previously offloaded from a large tool result.",
            [
                "type" => "object",
                "required" => ["reference"],
                "properties" => [
                    "reference" => [
                        "type" => "string",
                        "description" => "Offloaded content reference.",
                    ],
                    'pattern' => ['type' => 'string', 'description' => 'A regular expression or keyword to match.'],
                    'line_range' => [
                        'type' => 'object',
                        'description' => 'Inclusive range of 1-indexed lines. Combine with pattern to search within it.',
                        'required' => ['start', 'end'],
                        'properties' => [
                            'start' => ['type' => 'integer', 'minimum' => 1],
                            'end' => ['type' => 'integer', 'minimum' => 1],
                        ],
                    ],
                    'context_lines' => [
                        'type' => 'integer',
                        'description' => 'Lines on either side of each match (default 5), or the first N lines when used alone.',
                    ],
                ],
            ],
            function (array $input, ToolContext $context): array|string {
                $reference = $input['reference'] ?? null;
                if (!is_string($reference) || trim($reference) === '') {
                    throw new ToolException('An offloaded content reference is required.');
                }
                $reference = trim($reference);
                $offloaded = $this->retrieve($reference, $context->agent);
                if (!$offloaded instanceof OffloadedContent) {
                    throw new ToolException(sprintf(
                        'Reference not found: %s. Pass the reference exactly as listed in the preview.',
                        $reference,
                    ));
                }

                return $this->selectContent($offloaded->blocks(), $input);
            },
        );
    }

    /**
     * @param list<ContentBlock> $blocks
     * @param array<string, mixed> $input
     * @return list<ContentBlock>|string
     */
    private function selectContent(array $blocks, array $input): array|string
    {
        $pattern = $input['pattern'] ?? null;
        $range = $input['line_range'] ?? $input['lineRange'] ?? null;
        $contextLines = $input['context_lines'] ?? $input['contextLines'] ?? null;
        if ($pattern === null && $range === null && $contextLines === null) {
            return $blocks;
        }
        if (($pattern !== null && !is_string($pattern)) || ($contextLines !== null && !is_int($contextLines))) {
            throw new ToolException('pattern must be a string and context_lines must be an integer.');
        }
        $lineRange = null;
        if ($range !== null) {
            if (!is_array($range) || !is_int($range['start'] ?? null) || !is_int($range['end'] ?? null)) {
                throw new ToolException('line_range must contain integer start and end lines.');
            }
            $lineRange = ['start' => $range['start'], 'end' => $range['end']];
        } elseif ($pattern === null && $contextLines !== null) {
            $lineRange = ['start' => 1, 'end' => max(1, $contextLines)];
        }
        $parts = $this->textParts($blocks);
        if ($parts === []) {
            throw new ToolException('Search selectors require text or JSON. Request the full reference for binary content.');
        }
        $charsPerToken = TruncateMethod::CHARS_PER_TOKEN;
        $maxChars = min($this->maxResultTokens, intdiv(PHP_INT_MAX, $charsPerToken)) * $charsPerToken;

        return StashSearch::searchContent(implode("\n", $parts), $pattern, $lineRange, $contextLines ?? 5, $maxChars);
    }

    private function countResultTokens(
        ToolResultBlock $result,
        Model $model,
    ): int {
        return $model->countTokens([new Message(Role::User, [$result])]);
    }

    private function offloadWithTokenCount(
        ToolResultBlock $result,
        ?int $tokenCount,
        ?LocalAgent $agent = null,
    ): ToolResultBlock {
        $eligible = array_filter($result->content, self::canStore(...));
        if ($eligible === []) {
            return $result;
        }
        $store = $agent === null ? $this->standaloneStore : ($this->agentStores[$agent] ?? $this->standaloneStore);
        $references = [];
        $created = [];
        try {
            $aggregateReference = $store->put(
                $result->status,
                array_values(array_map(static fn (ContentBlock $block): array => $block->toArray(), $eligible)),
            );
            $created[] = $aggregateReference;
            foreach ($eligible as $index => $block) {
                $reference = $store->put($result->status, [$block->toArray()], $this->contentTypeForBlock($block));
                $created[] = $reference;
                $references[$index] = new OffloadedBlockReference($reference, $block, $this->describeBlock($block));
            }
            $content = [new TextBlock($this->previewText(array_values($eligible), $aggregateReference, array_values($references), $tokenCount))];
            foreach ($result->content as $index => $block) {
                $reference = $references[$index] ?? null;
                if ($reference === null) {
                    $content[] = $block;
                } elseif (!$block instanceof TextBlock && !$block instanceof JsonBlock) {
                    $content[] = new TextBlock($this->placeholderText($reference));
                }
            }
        } catch (\Throwable $error) {
            foreach ($created as $reference) {
                try {
                    $store->remove($reference);
                } catch (\Throwable) {
                    // Preserve the initial storage failure.
                }
            }
            throw $error;
        }
        if ($agent !== null) {
            $this->track($agent, $store, $created);
        }

        return new ToolResultBlock(
            toolUseId: $result->toolUseId,
            status: $result->status,
            content: $content,
            error: $result->error,
        );
    }

    private static function canStore(ContentBlock $block): bool
    {
        if ($block instanceof TextBlock) {
            return !$block instanceof OffloadedBlock && $block->text !== '';
        }
        if ($block instanceof ImageBlock || $block instanceof DocumentBlock) {
            $bytes = $block->source['bytes'] ?? null;

            return is_string($bytes) && $bytes !== '';
        }

        return $block instanceof JsonBlock;
    }

    /**
     * @param list<ContentBlock> $content
     * @param list<OffloadedBlockReference> $references
     */
    private function previewText(
        array $content,
        string $aggregateReference,
        array $references,
        ?int $tokenCount,
    ): string {
        $sections = [
            $tokenCount === null
                ? sprintf("[Offloaded: %d blocks]", count($content))
                : sprintf(
                    "[Offloaded: %d blocks, ~%s tokens]",
                    count($content),
                    number_format($tokenCount),
                ),
            "Full content offloaded. Tool result was stored externally due to size.",
        ];

        $guidance = [
            "Use the preview below to answer if possible.",
            "Use your available tools to selectively access only the data you need.",
        ];
        if ($this->includeRetrievalTool) {
            $guidance[] = sprintf(
                'Use %s with a reference and pattern or line_range to retrieve the relevant text.',
                $this->retrievalToolName,
            );
        }
        $sections[] = implode("\n", $guidance);

        $preview = $this->textPreview($content);
        if ($preview !== "") {
            $sections[] = $preview;
        }

        $referenceLines = ["[Stored references:]"];
        $referenceLines[] = sprintf(
            "  Reference: %s (all %d blocks)",
            $aggregateReference,
            count($content),
        );
        foreach ($references as $reference) {
            $referenceLines[] = sprintf(
                "  Block reference: %s (%s)",
                $reference->reference,
                $reference->description,
            );
        }
        $sections[] = implode("\n", $referenceLines);

        return implode("\n\n", $sections);
    }

    /** @param list<ContentBlock> $content */
    private function textPreview(array $content): string
    {
        return $this->truncate(implode("\n", $this->textParts($content)));
    }

    /**
     * @param list<ContentBlock> $content
     * @return list<string>
     */
    private function textParts(array $content): array
    {
        $parts = [];
        foreach ($content as $block) {
            if ($block instanceof TextBlock && !$block instanceof OffloadedBlock) {
                $parts[] = $block->text;
                continue;
            }

            if ($block instanceof JsonBlock) {
                $parts[] = $this->encodeJsonPretty($block->json);
            }
        }

        return $parts;
    }

    private function placeholderText(OffloadedBlockReference $reference): string
    {
        $block = $reference->block;
        if ($block instanceof ImageBlock) {
            return sprintf(
                "[image: %s, %s bytes | ref: %s]",
                $block->format,
                number_format($this->sourceSize($block->source)),
                $reference->reference,
            );
        }

        if ($block instanceof DocumentBlock) {
            return sprintf(
                "[document: %s, %s, %s bytes | ref: %s]",
                $block->format,
                $block->name,
                number_format($this->sourceSize($block->source)),
                $reference->reference,
            );
        }

        return sprintf(
            "[%s offloaded | ref: %s]",
            $block->type(),
            $reference->reference,
        );
    }

    private function contentTypeForBlock(ContentBlock $block): string
    {
        if ($block instanceof TextBlock) {
            return "text/plain";
        }

        if ($block instanceof JsonBlock) {
            return "application/json";
        }

        if ($block instanceof ImageBlock) {
            return "image/" . $block->format;
        }

        if ($block instanceof DocumentBlock) {
            return "application/" . $block->format;
        }

        return OffloadedContent::DEFAULT_CONTENT_TYPE;
    }

    private function describeBlock(ContentBlock $block): string
    {
        if ($block instanceof TextBlock) {
            return sprintf(
                "text/plain, %s chars",
                number_format(strlen($block->text)),
            );
        }

        if ($block instanceof JsonBlock) {
            return sprintf(
                "application/json, %s bytes",
                number_format(strlen($this->encodeJsonPretty($block->json))),
            );
        }

        if ($block instanceof ImageBlock) {
            return sprintf(
                "image/%s, %s bytes",
                $block->format,
                number_format($this->sourceSize($block->source)),
            );
        }

        if ($block instanceof DocumentBlock) {
            return sprintf(
                "%s, application/%s, %s bytes",
                $block->name,
                $block->format,
                number_format($this->sourceSize($block->source)),
            );
        }

        return sprintf(
            "%s, %s bytes",
            $block->type(),
            number_format(strlen(Json::encode($block->toArray()))),
        );
    }

    private function truncate(string $content): string
    {
        if ($content === "" || $this->previewTokens === 0) {
            return "";
        }

        $length = mb_strlen($content, 'UTF-8');
        if ($this->previewTokens >= ceil($length / 4)) {
            return $content;
        }
        $limit = $this->previewTokens * 4;
        $head = (int) ($limit * 0.6);
        $tail = $limit - $head;
        $preview = mb_substr($content, 0, $head, 'UTF-8')
            . "\n\n[... " . number_format($length - $limit) . " chars elided ...]\n\n"
            . mb_substr($content, -$tail, $tail, 'UTF-8');

        return mb_strlen($preview, 'UTF-8') < $length ? $preview : $content;
    }

    private function encodeJsonPretty(mixed $value): string
    {
        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR |
                    JSON_UNESCAPED_SLASHES |
                    JSON_UNESCAPED_UNICODE |
                    JSON_PRETTY_PRINT,
            );
        } catch (\JsonException $exception) {
            throw new \InvalidArgumentException(
                "Unable to encode value as JSON: " . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    /** @param array<string, mixed> $source */
    private function sourceSize(array $source): int
    {
        if (isset($source["bytes"]) && is_string($source["bytes"])) {
            return strlen($source["bytes"]);
        }

        if (isset($source["text"]) && is_string($source["text"])) {
            return strlen($source["text"]);
        }

        if (isset($source["content"]) && is_array($source["content"])) {
            return strlen(Json::encode($source["content"]));
        }

        if (isset($source["url"]) && is_string($source["url"])) {
            return strlen($source["url"]);
        }

        return strlen(Json::encode($source));
    }
}
