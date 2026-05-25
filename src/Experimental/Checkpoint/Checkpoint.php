<?php

declare(strict_types=1);

namespace Strands\Experimental\Checkpoint;

final readonly class Checkpoint implements \JsonSerializable
{
    public const SCHEMA_VERSION = '1.0';

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $appData
     */
    public function __construct(
        public CheckpointPosition $position,
        public int $cycleIndex = 0,
        public array $snapshot = [],
        public array $appData = [],
        public string $schemaVersion = self::SCHEMA_VERSION,
    ) {
        if ($this->schemaVersion !== self::SCHEMA_VERSION) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Checkpoints with schema version "%s" are not compatible with current version %s.',
                    $this->schemaVersion,
                    self::SCHEMA_VERSION,
                ),
            );
        }
    }

    /** @return array{position: string, cycle_index: int, snapshot: array<string, mixed>, app_data: array<string, mixed>, schema_version: string} */
    public function toArray(): array
    {
        return [
            'position' => $this->position->value,
            'cycle_index' => $this->cycleIndex,
            'snapshot' => $this->snapshot,
            'app_data' => $this->appData,
            'schema_version' => $this->schemaVersion,
        ];
    }

    /** @return array{position: string, cycle_index: int, snapshot: array<string, mixed>, app_data: array<string, mixed>, schema_version: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $version = (string) ($data['schema_version'] ?? '');
        if ($version !== self::SCHEMA_VERSION) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Checkpoints with schema version %s are not compatible with current version %s.',
                    var_export($version, true),
                    self::SCHEMA_VERSION,
                ),
            );
        }

        $snapshot = $data['snapshot'] ?? [];
        $appData = $data['app_data'] ?? [];
        if (!is_array($snapshot) || !is_array($appData)) {
            throw new \InvalidArgumentException('Checkpoint snapshot and app_data must be arrays.');
        }

        /** @var array<string, mixed> $snapshot */
        /** @var array<string, mixed> $appData */
        return new self(
            position: CheckpointPosition::from((string) ($data['position'] ?? '')),
            cycleIndex: (int) ($data['cycle_index'] ?? 0),
            snapshot: $snapshot,
            appData: $appData,
            schemaVersion: $version,
        );
    }
}
