<?php

declare(strict_types=1);

namespace Strands\Retry;

use Strands\Models\Model;
use Strands\Plugins\Plugin;

final readonly class RetryPlugin implements Plugin
{
    public function __construct(
        private ModelRetryStrategy $strategy = new ModelRetryStrategy(),
        private string $pluginName = 'retry',
    ) {
    }

    public function name(): string
    {
        return $this->pluginName;
    }

    public function decorateModel(Model $model): Model
    {
        if ($model instanceof RetryingModel) {
            return $model;
        }

        return new RetryingModel($model, $this->strategy);
    }
}
