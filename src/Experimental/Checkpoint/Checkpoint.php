<?php

declare(strict_types=1);

namespace Strands\Experimental\Checkpoint;

use Strands\Exceptions\CheckpointException;

final readonly class Checkpoint implements \JsonSerializable
{
    public const SCHEMA_VERSION = '1.0';

    public function __construct(
        public CheckpointPosition $position,
        public int $cycleIndex = 0,
        public string $schemaVersion = self::SCHEMA_VERSION,
    ) {
        if ($this->schemaVersion !== self::SCHEMA_VERSION) {
            throw new CheckpointException(sprintf(
                'Checkpoints with schema version "%s" are not compatible with current version %s.',
                $this->schemaVersion,
                self::SCHEMA_VERSION,
            ));
        }
    }

    /** @return array{position: string, cycle_index: int, schema_version: string} */
    public function toArray(): array
    {
        return [
            'position' => $this->position->value,
            'cycle_index' => $this->cycleIndex,
            'schema_version' => $this->schemaVersion,
        ];
    }

    /** @return array{position: string, cycle_index: int, schema_version: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $version = (string) ($data['schema_version'] ?? '');
        if ($version !== self::SCHEMA_VERSION) {
            throw new CheckpointException(sprintf(
                'Checkpoints with schema version %s are not compatible with current version %s.',
                var_export($version, true),
                self::SCHEMA_VERSION,
            ));
        }

        return new self(
            position: CheckpointPosition::from((string) ($data['position'] ?? '')),
            cycleIndex: (int) ($data['cycle_index'] ?? 0),
            schemaVersion: $version,
        );
    }
}
