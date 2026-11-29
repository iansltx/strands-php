<?php

declare(strict_types=1);

namespace Strands\Agent;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Strands\Runtime\AmpCancellationSignal;

final class CancellationToken implements CancellationSignal
{
    private readonly DeferredCancellation $source;

    public function __construct(private readonly ?CancellationSignal $parent = null)
    {
        $this->source = new DeferredCancellation();
    }

    public function cancel(): void
    {
        $this->source->cancel();
    }

    public function isCancelled(): bool
    {
        return $this->source->getCancellation()->isRequested() || ($this->parent?->isCancelled() ?? false);
    }

    /** @internal Returns a subscription when the parent chain supports native cancellation. */
    public function cancellation(): ?Cancellation
    {
        $own = $this->source->getCancellation();
        if ($this->parent === null) {
            return $own;
        }
        $native = match (true) {
            $this->parent instanceof self, $this->parent instanceof AmpCancellationSignal => $this->parent->cancellation(),
            default => null,
        };

        return $native === null ? null : new CompositeCancellation($own, $native);
    }
}
