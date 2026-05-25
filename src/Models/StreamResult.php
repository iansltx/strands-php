<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Messages\Message;
use Strands\Messages\StopReason;

final readonly class StreamResult
{
    /** @param array{userMessage: string}|null $redaction */
    public function __construct(
        public Message $message,
        public StopReason $stopReason,
        public ?ModelMetadataEvent $metadata = null,
        public ?array $redaction = null,
    ) {
    }
}
