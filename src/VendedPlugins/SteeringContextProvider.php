<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

interface SteeringContextProvider
{
    /** @return iterable<SteeringContextCallback> */
    public function contextCallbacks(): iterable;
}
