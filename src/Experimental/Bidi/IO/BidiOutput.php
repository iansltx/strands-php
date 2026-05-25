<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\IO;

use Strands\Experimental\Bidi\Agent\BidiAgent;
use Strands\Experimental\Bidi\Types\BidiOutputEvent;

interface BidiOutput
{
    public function start(BidiAgent $agent): void;

    public function stop(): void;

    public function write(BidiOutputEvent $event): void;
}
