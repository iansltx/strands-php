<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

interface AudioCapable extends BidiModel
{
    public function audioConfiguration(): AudioConfiguration;
}
