<?php

declare(strict_types=1);

namespace Strands\Hooks;

use Strands\Agent\ContinuationInput;

trait AcceptsContinuation
{
    /** @var list<ContinuationInput> */
    private array $continuationInputs = [];

    public function addContinuation(ContinuationInput $input): void
    {
        $this->continuationInputs[] = $input;
    }

    /** @return list<ContinuationInput> */
    public function takeContinuations(): array
    {
        $inputs = $this->continuationInputs;
        $this->continuationInputs = [];

        return $inputs;
    }

    /** @param list<ContinuationInput> $inputs */
    public function stageContinuations(array $inputs): void
    {
        $this->continuationInputs = $inputs;
    }
}
