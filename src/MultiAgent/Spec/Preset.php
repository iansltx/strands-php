<?php

declare(strict_types=1);

namespace Strands\MultiAgent\Spec;

use Strands\Models\Model;

/** A partial child configuration selected through agent_type. */
final readonly class Preset
{
    /** @param list<string>|null $tools */
    public function __construct(
        public ?string $instructions = null,
        public ?array $tools = null,
        public Model|string|null $model = null,
        public string $description = '',
    ) {
    }

    /** Describe the fields this role sets without exposing its instruction text or model object. */
    public function describe(): string
    {
        $parts = [];
        if ($this->instructions !== null) {
            $parts[] = 'instructions';
        }
        if ($this->tools !== null) {
            $parts[] = 'tools: ' . ($this->tools === [] ? 'none' : implode(', ', $this->tools));
        }
        if ($this->model !== null) {
            $parts[] = is_string($this->model) ? 'model: ' . $this->model : 'model';
        }
        if ($parts === []) {
            return $this->description;
        }

        $sets = 'sets ' . implode('; ', $parts);

        return $this->description !== '' ? $this->description . ' (' . $sets . ')' : $sets;
    }
}
