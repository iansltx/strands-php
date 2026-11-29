<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\Agent;
use Strands\Agent\InvocationContext;
use Strands\Agent\StateStore;
use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Tools\ToolSpec;

final class BeforeModelCallEvent extends HookEvent implements ContinuationHost
{
    use AcceptsContinuation;

    public readonly ?InvocationContext $invocationContext;

    /**
     * @param list<Message> $messages
     * @param list<ToolSpec>|null $toolSpecs
     */
    public function __construct(
        public Agent $agent,
        public array $messages,
        public ?StateStore $invocationState = null,
        public ?Model $model = null,
        public ?int $projectedInputTokens = null,
        public bool|string $cancel = false,
        public int $dynamicTrailingBlocks = 0,
        public readonly ?array $toolSpecs = null,
    ) {
        $this->invocationContext = $agent->currentInvocationContext();
    }
}
