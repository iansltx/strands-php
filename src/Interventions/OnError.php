<?php

declare(strict_types=1);

namespace Strands\Interventions;

enum OnError: string
{
    case Throw = 'throw';
    case Deny = 'deny';
    case Proceed = 'proceed';
}
