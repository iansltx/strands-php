<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\IO;

use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Experimental\Bidi\Types\BidiInputEvent;

interface BidiInput
{
    public function start(BidiAgent $agent): void;

    public function stop(): void;

    public function read(): ?BidiInputEvent;
}
