<?php

declare(strict_types=1);

namespace Strands\Interrupt;

use Strands\Exceptions\StrandsException;

final class InterruptException extends StrandsException
{
    public function __construct(public readonly Interrupt $interrupt)
    {
        parent::__construct('Agent interrupted: ' . $interrupt->name);
    }
}
