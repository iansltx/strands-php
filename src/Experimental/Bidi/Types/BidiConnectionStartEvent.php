<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Types;

final readonly class BidiConnectionStartEvent extends BidiEvent implements BidiOutputEvent
{
    public const TYPE = 'bidi_connection_start';

    public function __construct(public string $connectionId, public string $model)
    {
    }

    /** @return array{type: string, connection_id: string, model: string} */
    public function toArray(): array
    {
        return ['type' => self::TYPE, 'connection_id' => $this->connectionId, 'model' => $this->model];
    }
}
