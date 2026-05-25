<?php

declare(strict_types=1);

namespace Strands\Messages;

enum Role: string
{
    case User = 'user';
    case Assistant = 'assistant';
}
