<?php

declare(strict_types=1);

namespace Strands\Sandbox;

final readonly class FileInfo
{
    public function __construct(public string $name, public ?bool $isDir = null, public ?int $size = null)
    {
    }
}
