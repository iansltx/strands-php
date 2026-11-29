<?php

declare(strict_types=1);

namespace Strands\Models\Routing;

use Strands\Agent\CancellationSignal;
use Strands\Agent\InvocationContext;
use Strands\Messages\ContentBlock;
use Strands\Messages\Message;
use Strands\Tools\ToolSpec;

final readonly class RoutingContext
{
    /**
     * @param list<Message> $messages
     * @param string|list<ContentBlock>|null $systemPrompt
     * @param list<ToolSpec> $toolSpecs
     * @param list<RoutingCandidate> $candidates
     * @param list<RoutingAttempt> $attempts
     */
    public function __construct(
        public array $messages,
        public string|array|null $systemPrompt,
        public array $toolSpecs,
        public array $candidates,
        public array $attempts = [],
        public ?InvocationContext $invocationContext = null,
        public ?CancellationSignal $cancellationSignal = null,
    ) {
    }
}
