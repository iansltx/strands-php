<?php

declare(strict_types=1);

namespace Strands\Bidi\IO;

use Amp\Cancellation;
use Strands\Bidi\Agent\BidiAgent;
use Strands\Bidi\Types\BidiOutputEvent;

interface OutputStream
{
    public function start(BidiAgent $agent): void;

    public function write(BidiOutputEvent $event, Cancellation $cancellation): void;

    public function stop(): void;
}
