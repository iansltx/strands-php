<?php

declare(strict_types=1);

namespace Strands\Agent;

final class InflightInvocation
{
    public ?AgentResult $result = null;

    public ?\Throwable $error = null;

    private bool $settled = false;

    public function settled(): bool
    {
        return $this->settled;
    }

    public function settle(?AgentResult $result, ?\Throwable $error): void
    {
        if ($this->settled) {
            return;
        }

        $this->result = $result;
        $this->error = $error;
        $this->settled = true;
    }
}
