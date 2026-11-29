<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Amp\Cancellation;
use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\Types\AudioDelta;
use Strands\Bidi\Types\BidiMessage;

interface InputStream
{
    public function start(BidiAgent $agent): void;

    /** Null signals the end of input. */
    public function read(Cancellation $cancellation): string|BidiMessage|AudioDelta|null;

    public function stop(): void;
}
