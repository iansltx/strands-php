<?php

declare(strict_types=1);

namespace Strands\Retry;

use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;
use Strands\Plugins\ModelDecorator;

final class RetryingModel extends ModelDecorator
{
    public function __construct(
        Model $inner,
        private readonly ModelRetryStrategy $strategy = new ModelRetryStrategy(),
    ) {
        parent::__construct($inner);
    }

    public function retryStrategy(): ModelRetryStrategy
    {
        return $this->strategy;
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(
        array $messages,
        ?StreamOptions $options = null,
    ): iterable {
        return $this->strategy->stream(
            fn(): iterable => $this->inner->stream($messages, $options),
        );
    }
}
