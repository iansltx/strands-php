<?php

declare(strict_types=1);

namespace Strands\Tools;

use Generator;
use Strands\Agent\Agent;
use Strands\Agent\InvokeOptions;
use Strands\Exceptions\ConcurrentInvocationException;
use Strands\Messages\CitationsBlock;
use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Messages\StopReason;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Support\Json;

final class AgentTool implements Tool
{
    public const DELEGATION_DESCRIPTION_SUFFIX =
        ' Calling this tool will return its response directly to the user as the final answer.'
        . ' It should be the only tool called in the turn.';

    private function __construct(
        private readonly Agent $agent,
        private readonly string $toolName,
        private readonly string $toolDescription,
        private readonly bool $preserveContext,
        public readonly bool $delegate,
    ) {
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
        yield from [];

        $input = $context->toolUse->input;
        $prompt = is_array($input) ? (string) ($input['input'] ?? '') : '';
        $restore = !$this->preserveContext;
        $snapshot = $restore ? $this->agent->takeSnapshot() : null;

        try {
            $result = $this->agent->invoke(
                $prompt,
                new InvokeOptions(
                    invocationState: $context->invocationState->all(),
                    cancellationSignal: $context->cancellationSignal,
                    invocationContext: $context->invocationContext,
                ),
            );
            $context->invocationState->replace($result->invocationState);
            if ($result->stopReason === StopReason::Cancelled && $result->cancelSignalSet) {
                return new ToolResultBlock(
                    $context->toolUse->toolUseId,
                    'error',
                    [new TextBlock(sprintf("Agent '%s' cancelled", $this->toolName))],
                );
            }
            $content = $this->delegate
                ? $this->delegatedContent($result->lastMessage->content)
                : [new TextBlock($result->text())];
            if ($content === []) {
                $content = [new TextBlock($result->text())];
            }

            return new ToolResultBlock($context->toolUse->toolUseId, 'success', $content);
        } catch (ConcurrentInvocationException) {
            $restore = false;

            return new ToolResultBlock(
                $context->toolUse->toolUseId,
                'error',
                [new TextBlock(sprintf("Agent '%s' is already processing a request", $this->toolName))],
            );
        } catch (\Throwable $exception) {
            return new ToolResultBlock(
                $context->toolUse->toolUseId,
                'error',
                [new TextBlock('Agent error: ' . $exception->getMessage())],
            );
        } finally {
            if ($restore && $snapshot !== null) {
                $this->agent->loadSnapshot($snapshot);
            }
        }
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
