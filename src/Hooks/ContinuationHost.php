<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\ContinuationInput;

interface ContinuationHost
{
    public function addContinuation(ContinuationInput $input): void;

    /** @return list<ContinuationInput> */
    public function takeContinuations(): array;

    /** @param list<ContinuationInput> $inputs */
    public function stageContinuations(array $inputs): void;
}
