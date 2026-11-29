<?php

declare(strict_types=1);

namespace Strands\Tools;

use Generator;
use Strands\Agent\Agent;
use Strands\Agent\AgentResult;
use Strands\Agent\Snapshot;
use Strands\Interrupt\InterruptException;
use Strands\Messages\CitationsBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Support\Json;

final class AgentTool implements Tool
{
    public const DELEGATION_DESCRIPTION_SUFFIX =
        ' Calling this tool will return its response directly to the user as the final answer.'
        . ' It should be the only tool called in the turn.';

    private readonly ?Snapshot $initialSnapshot;
    private bool $running = false;

    private function __construct(
        private readonly Agent $agent,
        private readonly string $toolName,
        private readonly string $toolDescription,
        private readonly bool $preserveContext,
        public readonly bool $delegate,
    ) {
        $this->initialSnapshot = $preserveContext ? null : $agent->takeSnapshot();
    }

    public static function fromAgent(
        Agent $agent,
        ?string $name,
        ?string $description,
        bool $preserveContext,
        bool $delegate,
    ): self {
        $toolName = $name ?? preg_replace('/[^a-zA-Z0-9_-]+/', '_', strtolower($agent->name()));
        if (!is_string($toolName) || $toolName === '') {
            $toolName = 'agent';
        }
        $resolvedDescription = $description ?? ($agent->description() ?? 'Invoke the child Strands agent.');
        if ($delegate) {
            $resolvedDescription .= self::DELEGATION_DESCRIPTION_SUFFIX;
        }

        return new self($agent, $toolName, $resolvedDescription, $preserveContext, $delegate);
    }

    public function name(): string
    {
        return $this->toolName;
    }

    public function description(): string
    {
        return $this->toolDescription;
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec($this->toolName, $this->toolDescription, [
            'type' => 'object',
            'required' => ['input'],
            'properties' => ['input' => ['type' => 'string']],
        ]);
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        $runner = new ChildAgentToolRunner($context, 'v1:agent_as_tool');
        if ($this->running || $this->agent->isInvoking()) {
            return $runner->failed(sprintf("Agent '%s' is already processing a request", $this->toolName));
        }
        $input = $context->toolUse->input;
        $prompt = is_array($input) ? ($input['input'] ?? null) : $input;
        if (!is_string($prompt)) {
            return $runner->failed('Agent tool input must be a string.');
        }

        $this->running = true;
        $snapshot = null;
        try {
            if ($this->initialSnapshot !== null) {
                $snapshot = $this->agent->takeSnapshot();
                $this->agent->loadSnapshot($this->initialSnapshot);
            }

            return yield from $runner->run(
                $this->agent,
                $prompt,
                $this->renderResult(...),
                persistInterruptedTurn: !$this->preserveContext,
            );
        } catch (InterruptException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            return $runner->failed('Agent error: ' . $exception->getMessage());
        } finally {
            try {
                if ($snapshot !== null) {
                    $this->agent->loadSnapshot($snapshot);
                }
            } finally {
                $this->running = false;
            }
        }
    }

    /** @return list<ContentBlock> */
    private function renderResult(AgentResult $result): array
    {
        $content = $this->delegate ? $this->delegatedContent($result->lastMessage->content) : [];

        return $content === [] ? [new TextBlock($result->text())] : $content;
    }

    /**
     * @param list<ContentBlock> $content
     * @return list<ContentBlock>
     */
    private function delegatedContent(array $content): array
    {
        $blocks = [];
        foreach ($content as $block) {
            if ($block instanceof TextBlock) {
                $blocks[] = $block;
                continue;
            }
            if ($block instanceof JsonBlock) {
                $blocks[] = new TextBlock(Json::encode($block->json));
                continue;
            }
            if ($block instanceof CitationsBlock) {
                $cited = [];
                foreach ($block->content as $item) {
                    if (isset($item['text']) && is_string($item['text'])) {
                        $cited[] = $item['text'];
                    }
                }
                if ($cited !== []) {
                    $blocks[] = new TextBlock(implode("\n", $cited));
                }
            }
        }

        return $blocks;
    }
}
