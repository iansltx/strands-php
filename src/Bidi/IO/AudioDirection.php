<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

enum AudioDirection: string
{
    case Input = 'input';
    case Output = 'output';
}
