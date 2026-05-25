<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

final class NovaSonicBidiTransport extends AbstractProviderBidiTransport
{
    protected function providerLabel(): string
    {
        return 'Nova Sonic';
    }
}
