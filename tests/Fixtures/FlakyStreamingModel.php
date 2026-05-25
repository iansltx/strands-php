<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use RuntimeException;
use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelStreamEvent;
use Strands\Models\StreamOptions;

final class FlakyStreamingModel extends Model
{
    public int $calls = 0;

    public function __construct(private readonly int $failuresBeforeSuccess)
    {
        parent::__construct(['modelId' => 'flaky']);
    }

    /**
     * @param list<Message> $messages
     * @return iterable<ModelStreamEvent>
     */
    public function stream(
        array $messages,
        ?StreamOptions $options = null,
    ): iterable {
        $this->calls++;
        if ($this->calls <= $this->failuresBeforeSuccess) {
            throw new RuntimeException('transient failure');
        }

        yield from Events::text('ok');
    }
}
