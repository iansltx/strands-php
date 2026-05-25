<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class BidiErrorEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'bidi_error';

    /** @param array<string, mixed>|null $details */
    public function __construct(public \Throwable $error, public ?array $details = null)
    {
    }

    /** @return array{type: string, message: string, code: string, details: array<string, mixed>|null} */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
            'message' => $this->error->getMessage(),
            'code' => $this->error::class,
            'details' => $this->details,
        ];
    }
}
