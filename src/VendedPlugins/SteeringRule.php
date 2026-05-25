<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

final readonly class SteeringRule implements \JsonSerializable
{
    public function __construct(
        public string $name,
        public string $guidance,
        public ?string $when = null,
    ) {
        if ($this->name === '') {
            throw new \InvalidArgumentException('Steering rule name cannot be empty.');
        }

        if ($this->guidance === '') {
            throw new \InvalidArgumentException('Steering rule guidance cannot be empty.');
        }
    }

    public function render(): string
    {
        $lines = [sprintf('- %s: %s', $this->name, $this->guidance)];
        if ($this->when !== null && $this->when !== '') {
            $lines[] = '  When: ' . $this->when;
        }

        return implode("\n", $lines);
    }

    /** @return array{name: string, guidance: string, when?: string} */
    public function jsonSerialize(): array
    {
        $data = [
            'name' => $this->name,
            'guidance' => $this->guidance,
        ];
        if ($this->when !== null && $this->when !== '') {
            $data['when'] = $this->when;
        }

        return $data;
    }
}
