<?php

declare(strict_types=1);

namespace Strands\Injection;

enum InjectionTrigger: string
{
    case UserTurn = 'userTurn';
    case EveryTurn = 'everyTurn';
}
