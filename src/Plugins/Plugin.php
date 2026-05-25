<?php

declare(strict_types=1);

namespace Strands\Plugins;

use Strands\Models\Model;

interface Plugin
{
    public function name(): string;

    public function decorateModel(Model $model): Model;
}
