<?php

declare(strict_types=1);

namespace Strands\Memory\Extraction;

use Strands\Messages\Message;

/**
 * A buffered message and its monotonically increasing sequence number.
 *
 * @internal coordinator bookkeeping
 */
final readonly class BufferedMessage
{
    public function __construct(public int $seq, public Message $message)
    {
    }
}
