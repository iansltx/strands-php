<?php

declare(strict_types=1);

namespace Strands\Models;

use Strands\Agent\CancellationSignal;

/** A Vercel AI SDK LanguageModelV3 streaming provider. */
interface VercelLanguageModel
{
    public function modelId(): string;

    public function provider(): string;

    /**
     * File prompt parts carry base64 strings or an array with a `url` key.
     *
     * @param array<string, mixed> $options LanguageModelV3 call options
     * @return iterable<array<string, mixed>> LanguageModelV3 stream parts
     */
    public function doStream(array $options, ?CancellationSignal $cancellation = null): iterable;
}
