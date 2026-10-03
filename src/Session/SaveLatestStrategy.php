<?php

declare(strict_types=1);

namespace Strands\Session;

enum SaveLatestStrategy: string
{
    case Message = 'message';
    case Invocation = 'invocation';
    case Trigger = 'trigger';
}
