<?php

declare(strict_types=1);

namespace Strands\Tests\Fixtures;

use Strands\Messages\Role;
use Strands\Messages\StopReason;
use Strands\Models\Metrics;
use Strands\Models\ModelContentBlockDeltaEvent;
use Strands\Models\ModelContentBlockStartEvent;
use Strands\Models\ModelContentBlockStopEvent;
use Strands\Models\ModelMessageStartEvent;
use Strands\Models\ModelMessageStopEvent;
use Strands\Models\ModelMetadataEvent;
use Strands\Models\ModelStreamEvent;
use Strands\Models\Usage;

final class Events
{
    /** @return list<ModelStreamEvent> */
    public static function text(string $text, StopReason $reason = StopReason::EndTurn): array
    {
        return [
            new ModelMessageStartEvent(Role::Assistant),
            new ModelContentBlockStartEvent(),
            new ModelContentBlockDeltaEvent(['type' => 'textDelta', 'text' => $text]),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent($reason),
            new ModelMetadataEvent(new Usage(2, 3), new Metrics(12.5)),
        ];
    }

    /** @return list<ModelStreamEvent> */
    public static function toolUse(string $name, string $id, string $json): array
    {
        return [
            new ModelMessageStartEvent(Role::Assistant),
            new ModelContentBlockStartEvent(['type' => 'toolUseStart', 'name' => $name, 'toolUseId' => $id]),
            new ModelContentBlockDeltaEvent(['type' => 'toolUseInputDelta', 'input' => $json]),
            new ModelContentBlockStopEvent(),
            new ModelMessageStopEvent(StopReason::ToolUse),
        ];
    }
}
