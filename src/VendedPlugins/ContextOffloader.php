<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Agent\Agent;
use Strands\Messages\ContentBlock;
use Strands\Messages\DocumentBlock;
use Strands\Messages\ImageBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\Message;
use Strands\Messages\Role;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Models\Model;
use Strands\Plugins\Plugin;
use Strands\Plugins\RuntimePlugin;
use Strands\Support\Json;
use Strands\Exceptions\ToolException;
use Strands\Storage\Storage;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;
use Strands\Tools\ToolName;
use Strands\Tools\ToolProvider;
use Strands\Tools\ToolRegistry;

final readonly class ContextOffloader implements
    Plugin,
    RuntimePlugin,
    ToolProvider
{
    private OffloadedContentStore $store;

    /** @var \Closure(string, int): bool|null */
    private ?\Closure $offloadPredicate;

    /** @param callable(string, int): bool|null $shouldOffload */
    public function __construct(
        OffloadedContentStore|Storage $store = new InMemoryOffloadedContentStore(),
        private int $maxResultTokens = 2_500,
        private int $previewTokens = 1_000,
        private bool $includeRetrievalTool = true,
        private string $retrievalToolName = "retrieve_offloaded_content",
        private string $pluginName = "context_offloader",
        ?callable $shouldOffload = null,
    ) {
        $this->store = $store instanceof Storage ? new StorageOffloadedContentStore($store) : $store;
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
        $registry = $agent->toolRegistry();

        foreach ($registry->all() as $tool) {
            if (
                $tool instanceof ContextOffloadingTool ||
                $tool->name() === $this->retrievalToolName
            ) {
                continue;
            }

            $registry->add(new ContextOffloadingTool($tool, $this));
        }

        if ($this->includeRetrievalTool) {
            $registry->add($this->retrievalTool());
        }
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

    public function retrieve(string $reference): ?OffloadedContent
    {
        return $this->store->get($reference);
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
            return ($this->offloadPredicate)($toolName, $tokenCount);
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
                ],
            ],
            function (array $input): array {
                $reference = (string) ($input["reference"] ?? "");
                $offloaded = $this->store->get($reference);
                if (!$offloaded instanceof OffloadedContent) {
                    throw new ToolException(sprintf('Reference not found: %s', $reference));
                }

                return $offloaded->blocks();
            },
        );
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
    ): ToolResultBlock {
        $aggregateReference = $this->store->put(
            $result->status,
            array_map(
                static fn(ContentBlock $block): array => $block->toArray(),
                $result->content,
            ),
            OffloadedContent::DEFAULT_CONTENT_TYPE,
        );

        $references = [];
        foreach ($result->content as $block) {
            $reference = $this->store->put(
                $result->status,
                [$block->toArray()],
                $this->contentTypeForBlock($block),
            );
            $references[] = new OffloadedBlockReference(
                reference: $reference,
                block: $block,
                description: $this->describeBlock($block),
            );
        }

        $content = [
            new TextBlock(
                $this->previewText(
                    $result->content,
                    $aggregateReference,
                    $references,
                    $tokenCount,
                ),
            ),
        ];

        foreach ($references as $reference) {
            if (
                $reference->block instanceof TextBlock ||
                $reference->block instanceof JsonBlock
            ) {
                continue;
            }

            $content[] = new TextBlock($this->placeholderText($reference));
        }

        return new ToolResultBlock(
            toolUseId: $result->toolUseId,
            status: $result->status,
            content: $content,
            error: $result->error,
        );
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
                'You can also use %s with {"reference":"..."} to retrieve a stored block.',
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
        $parts = [];
        foreach ($content as $block) {
            if ($block instanceof TextBlock && $block->text !== "") {
                $parts[] = $block->text;
                continue;
            }

            if ($block instanceof JsonBlock) {
                $parts[] = $this->encodeJsonPretty($block->json);
            }
        }

        return $this->truncate(implode("\n", $parts));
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

        $limit = $this->previewTokens * 4;
        if (strlen($content) <= $limit) {
            return $content;
        }

        return rtrim(substr($content, 0, $limit)) . "\n…";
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
