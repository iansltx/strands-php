<?php

declare(strict_types=1);

namespace Strands\Telemetry;

final readonly class ExceptionEvent implements \JsonSerializable
{
    public function __construct(
        public string $class,
        public string $message,
        public int $code,
    ) {
    }

    public static function fromThrowable(\Throwable $exception): self
    {
        return new self(
            class: get_class($exception),
            message: $exception->getMessage(),
            code: $exception->getCode(),
        );
    }

    /** @return array{class: string, message: string, code: int} */
    public function toArray(): array
    {
        return [
            'class' => $this->class,
            'message' => $this->message,
            'code' => $this->code,
        ];
    }

    /** @return array{class: string, message: string, code: int} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
