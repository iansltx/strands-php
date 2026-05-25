<?php

declare(strict_types=1);

namespace Strands\Experimental\Steering\Core;

use Strands\VendedPlugins\SteeringRule;

final readonly class SteeringAction implements \JsonSerializable
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public string $name,
        public string $guidance,
        public ?string $when = null,
        public array $metadata = [],
    ) {
        if ($this->name === '') {
            throw new \InvalidArgumentException('Steering action name cannot be empty.');
        }
        if ($this->guidance === '') {
            throw new \InvalidArgumentException('Steering action guidance cannot be empty.');
        }
    }

    public function toRule(): SteeringRule
    {
        return new SteeringRule($this->name, $this->guidance, $this->when);
    }

    /** @return array{name: string, guidance: string, when?: string, metadata?: array<string, mixed>} */
    public function toArray(): array
    {
        $data = ['name' => $this->name, 'guidance' => $this->guidance];
        if ($this->when !== null && $this->when !== '') {
            $data['when'] = $this->when;
        }
        if ($this->metadata !== []) {
            $data['metadata'] = $this->metadata;
        }

        return $data;
    }

    /** @return array{name: string, guidance: string, when?: string, metadata?: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
