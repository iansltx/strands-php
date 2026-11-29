<?php

declare(strict_types=1);

namespace Strands\Plugins;

use Strands\Messages\Message;
use Strands\Models\Model;
use Strands\Models\ModelInfo;
use Strands\Models\StreamOptions;

abstract class ModelDecorator extends Model
{
    public function __construct(protected readonly Model $inner)
    {
        parent::__construct($inner->getConfig());
    }

    public function innerModel(): Model
    {
        return $this->inner;
    }

    /** @param array<string, mixed> $config */
    public function updateConfig(array $config): void
    {
        $this->inner->updateConfig($config);
        parent::updateConfig($this->inner->getConfig());
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->inner->getConfig();
    }

    public function modelId(): ?string
    {
        return $this->inner->modelId();
    }

    public function providerName(): ?string
    {
        return $this->inner->providerName();
    }

    public function usesBedrock(): bool
    {
        return $this->inner->usesBedrock();
    }

    public function supportsStructuredOutput(): bool
    {
        return $this->inner->supportsStructuredOutput();
    }

    public function negotiatesStructuredOutput(): bool
    {
        return $this->inner->negotiatesStructuredOutput();
    }

    public function contextWindowLimit(): ?int
    {
        return $this->inner->contextWindowLimit();
    }

    public function modelInfo(): ModelInfo
    {
        return $this->inner->modelInfo();
    }

    /** @param list<Message> $messages */
    public function prepareModelCall(
        array $messages,
        ?StreamOptions $options = null,
    ): void {
        $this->inner->prepareModelCall($messages, $options);
    }

    public function isStateful(): bool
    {
        return $this->inner->isStateful();
    }

    /** @param list<Message> $messages */
    public function countTokens(
        array $messages,
        ?StreamOptions $options = null,
    ): int {
        return $this->inner->countTokens($messages, $options);
    }
}
