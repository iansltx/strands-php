<?php

declare(strict_types=1);

namespace Strands\Bidi\Types;

final readonly class BidiConnectionRestartEvent extends BidiEvent
{
    public const string TYPE = 'bidi_connection_restart';

    public function __construct(
        public string $reason,
        public ?\Throwable $timeoutError = null,
        public bool $turnInterrupted = false,
    ) {
        Wire::literal($reason, ['timeout', 'scheduled']);
    }

    public function type(): string
    {
        return self::TYPE;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => self::TYPE,
            'reason' => $this->reason,
            'timeout_error' => $this->timeoutError,
            'turn_interrupted' => $this->turnInterrupted,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        self::checkType($data, self::TYPE);
        $error = $data['timeout_error'] ?? null;
        if ($error !== null && !$error instanceof \Throwable) {
            throw new \InvalidArgumentException('timeout_error must be an exception or null.');
        }
        return new self(
            Wire::string($data, 'reason'),
            $error,
            array_key_exists('turn_interrupted', $data) ? Wire::bool($data, 'turn_interrupted') : false,
        );
    }
}
