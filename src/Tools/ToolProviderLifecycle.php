<?php

declare(strict_types=1);

namespace Strands\Tools;

interface ToolProviderLifecycle extends ToolProvider
{
    /** @return iterable<mixed> */
    public function loadTools(): iterable;

    public function addConsumer(mixed $consumerId): void;

    public function removeConsumer(mixed $consumerId): void;
}
