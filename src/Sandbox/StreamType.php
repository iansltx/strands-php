<?php

declare(strict_types=1);

namespace Strands\Sandbox;

enum StreamType: string
{
    case Stdout = 'stdout';
    case Stderr = 'stderr';
}
