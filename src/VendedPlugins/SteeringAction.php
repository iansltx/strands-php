<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

final readonly class SteeringAction implements \JsonSerializable
{
    public const TYPE_PROCEED = 'proceed';
    public const TYPE_GUIDE = 'guide';
    public const TYPE_INTERRUPT = 'interrupt';

    /** @var list<string> */
    private const VALID_TYPES = [
        self::TYPE_PROCEED,
        self::TYPE_GUIDE,
        self::TYPE_INTERRUPT,
    ];

    public function __construct(
        public string $type,
        public string $reason,
    ) {
        if (!in_array($this->type, self::VALID_TYPES, true)) {
            throw new \InvalidArgumentException(
                sprintf('Unknown steering action type "%s".', $this->type),
            );
        }
    }

    public static function proceed(
        string $reason = 'Allow execution to continue.',
    ): self {
        return new self(self::TYPE_PROCEED, $reason);
    }

    public static function guide(string $reason): self
    {
        return new self(self::TYPE_GUIDE, $reason);
    }

    public static function interrupt(string $reason): self
    {
        return new self(self::TYPE_INTERRUPT, $reason);
    }

    public function isProceed(): bool
    {
        return $this->type === self::TYPE_PROCEED;
    }

    public function isGuide(): bool
    {
        return $this->type === self::TYPE_GUIDE;
    }

    public function isInterrupt(): bool
    {
        return $this->type === self::TYPE_INTERRUPT;
    }

    /** @return array{type: string, reason: string} */
    public function jsonSerialize(): array
    {
        return [
            'type' => $this->type,
            'reason' => $this->reason,
        ];
    }
}
