<?php

declare(strict_types=1);

namespace Strands\Experimental\Hooks;

use Strands\Experimental\Bidi\Agent\BidiAgent;

final class BidiInterruptionEvent extends BidiHookEvent
{
    public function __construct(
        BidiAgent $agent,
        public readonly string $reason,
        public readonly ?string $interruptedResponseId = null,
    ) {
        if (!in_array($this->reason, ['user_speech', 'error'], true)) {
            throw new \InvalidArgumentException('Interruption reason must be user_speech or error.');
        }

        parent::__construct($agent);
    }
}
