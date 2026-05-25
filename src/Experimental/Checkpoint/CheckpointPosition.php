<?php

declare(strict_types=1);

namespace Strands\Experimental\Checkpoint;

enum CheckpointPosition: string
{
    case AfterModel = 'after_model';
    case AfterTools = 'after_tools';
}
