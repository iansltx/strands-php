<?php

declare(strict_types=1);

namespace Strands\Experimental\Bidi\Models;

final class GeminiLiveBidiTransport extends AbstractProviderBidiTransport
{
    protected function providerLabel(): string
    {
        return 'Gemini Live';
    }
}
