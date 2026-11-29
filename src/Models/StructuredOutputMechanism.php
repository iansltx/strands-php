<?php

declare(strict_types=1);

namespace Strands\Models;

/** @internal */
enum StructuredOutputMechanism: string
{
    case Forced = 'forced';
    case Native = 'native';
    case Auto = 'auto';
}
