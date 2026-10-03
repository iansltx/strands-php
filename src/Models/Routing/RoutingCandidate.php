<?php

declare(strict_types=1);

namespace Strands\Models\Routing;

use Strands\Models\Model;
use Strands\Support\Json;

final readonly class RoutingCandidate
{
    /** @param array<string, mixed>|null $metadata */
    public function __construct(
        public Model $model,
        public ?string $name = null,
        public ?string $description = null,
        public ?array $metadata = null,
    ) {
        if ($this->metadata === null) {
            return;
        }

        foreach (array_keys($this->metadata) as $key) {
            if (!is_string($key)) {
                throw new \TypeError("metadata keys must be strings");
            }
        }

        try {
            Json::encode($this->metadata);
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException(
                "metadata must be JSON-serializable: " . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }
}
