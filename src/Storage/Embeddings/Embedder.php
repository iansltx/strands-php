<?php

declare(strict_types=1);

namespace Strands\Storage\Embeddings;

interface Embedder
{
    /** @return list<float> */
    public function embed(string $text): array;
}
