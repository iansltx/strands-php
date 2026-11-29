<?php

declare(strict_types=1);

namespace Strands\Interrupt;

use Strands\Exceptions\StrandsException;

final class InterruptException extends StrandsException
{
    /** @var non-empty-list<Interrupt> */
    public readonly array $interrupts;

    /** @param list<Interrupt> $additionalInterrupts */
    public function __construct(
        public readonly Interrupt $interrupt,
        array $additionalInterrupts = [],
    ) {
        $this->interrupts = [$interrupt, ...$additionalInterrupts];
        parent::__construct('Agent interrupted: ' . $interrupt->name);
    }
}
