<?php

declare(strict_types=1);

namespace Strands\Agent;

final readonly class ContinuationInput
{
    /**
     * @param string|\Strands\Messages\ContentBlock|\Strands\Messages\Message|list<mixed> $input
     * @param null|\Closure(): void $onAppended
     * @param null|\Closure(\Throwable): void $onAbandoned
     */
    public function __construct(
        public mixed $input,
        public ?\Closure $onAppended = null,
        public ?\Closure $onAbandoned = null,
    ) {
    }
}
