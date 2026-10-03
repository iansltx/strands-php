<?php

declare(strict_types=1);

namespace Strands\Session;

interface IdentifiedSessionManager extends SessionManager
{
    public function sessionId(): ?string;
}
