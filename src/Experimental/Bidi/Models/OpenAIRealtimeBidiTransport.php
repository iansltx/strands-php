<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

final class OpenAIRealtimeBidiTransport extends AbstractProviderBidiTransport
{
    protected function providerLabel(): string
    {
        return 'OpenAI Realtime';
    }
}
