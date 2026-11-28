<?php

declare(strict_types=1);

namespace Strands\Models;

final readonly class ModelCapabilities
{
    /** @param list<string>|null $acceptedMimeTypes */
    public function __construct(
        public ?bool $stateful = null,
        public ?string $promptCaching = null,
        public ?bool $forcedToolChoice = null,
        public ?bool $nativeStructuredOutput = null,
        public ?bool $serverSideSummary = null,
        public ?bool $temporaryMessages = null,
        public ?string $deferredToolLoading = null,
        public ?string $reasoningProvider = null,
        public ?array $acceptedMimeTypes = null,
        public ?string $defaultEffort = null,
        public ?bool $toolUse = null,
        public ?string $chatCompletionsTools = null,
        public ?string $systemPromptPlacement = null,
    ) {
    }

    public function acceptsMimeType(string $mimeType): bool
    {
        if ($this->acceptedMimeTypes === null) {
            return true;
        }

        $type = strtolower(trim(explode(';', $mimeType, 2)[0]));
        $wildcard = explode('/', $type, 2)[0] . '/*';
        foreach ($this->acceptedMimeTypes as $accepted) {
            $accepted = strtolower($accepted);
            if ($accepted === $type || $accepted === $wildcard) {
                return true;
            }
        }

        return false;
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $mimeTypes = $data['acceptedMimeTypes'] ?? null;

        return new self(
            stateful: self::bool($data['stateful'] ?? null),
            promptCaching: self::string($data['promptCaching'] ?? null),
            forcedToolChoice: self::bool($data['forcedToolChoice'] ?? null),
            nativeStructuredOutput: self::bool($data['nativeStructuredOutput'] ?? null),
            serverSideSummary: self::bool($data['serverSideSummary'] ?? null),
            temporaryMessages: self::bool($data['temporaryMessages'] ?? null),
            deferredToolLoading: self::string($data['deferredToolLoading'] ?? null),
            reasoningProvider: self::string($data['reasoningProvider'] ?? null),
            acceptedMimeTypes: is_array($mimeTypes) ? array_values(array_filter($mimeTypes, is_string(...))) : null,
            defaultEffort: self::string($data['defaultEffort'] ?? null),
            toolUse: self::bool($data['toolUse'] ?? null),
            chatCompletionsTools: self::string($data['chatCompletionsTools'] ?? null),
            systemPromptPlacement: self::string($data['systemPromptPlacement'] ?? null),
        );
    }

    private static function bool(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
