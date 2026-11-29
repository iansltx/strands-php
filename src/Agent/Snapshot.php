<?php

declare(strict_types=1);

namespace Strands\Agent;

use Strands\Messages\ContentBlock;
use Strands\Messages\ContentBlockFactory;
use Strands\Messages\Message;
use Strands\Types\SnapshotException;

final readonly class Snapshot implements \JsonSerializable
{
    public const SCHEMA_VERSION = "1.0";
    public const SCOPE_AGENT = "agent";
    public const SCOPE_MULTI_AGENT = "multiAgent";

    public const FIELD_MESSAGES = "messages";
    public const FIELD_STATE = "state";
    public const FIELD_CONVERSATION_MANAGER_STATE = "conversation_manager_state";
    public const FIELD_INTERRUPT_STATE = "interrupt_state";
    public const FIELD_SYSTEM_PROMPT = "system_prompt";
    public const FIELD_MODEL_STATE = "model_state";

    public const PRESET_SESSION = "session";
    public const SNAPSHOT_SCHEMA_VERSION = self::SCHEMA_VERSION;

    /** @var list<string> */
    public const VALID_SCOPES = [self::SCOPE_AGENT, self::SCOPE_MULTI_AGENT];

    /** @var list<string> */
    public const ALL_FIELDS = [
        self::FIELD_MESSAGES,
        self::FIELD_STATE,
        self::FIELD_CONVERSATION_MANAGER_STATE,
        self::FIELD_INTERRUPT_STATE,
        self::FIELD_SYSTEM_PROMPT,
        self::FIELD_MODEL_STATE,
    ];

    /** @var list<string> */
    public const ALL_SNAPSHOT_FIELDS = self::ALL_FIELDS;

    /** @var array<string, list<string>> */
    public const PRESETS = [
        self::PRESET_SESSION => [
            self::FIELD_MESSAGES,
            self::FIELD_STATE,
            self::FIELD_CONVERSATION_MANAGER_STATE,
            self::FIELD_INTERRUPT_STATE,
            self::FIELD_MODEL_STATE,
        ],
    ];

    /** @var array<string, list<string>> */
    public const SNAPSHOT_PRESETS = self::PRESETS;

    /** @var array<string, string> */
    private const FIELD_ALIASES = [
        "appState" => self::FIELD_STATE,
        "app_state" => self::FIELD_STATE,
        "state" => self::FIELD_STATE,
        "systemPrompt" => self::FIELD_SYSTEM_PROMPT,
        "system_prompt" => self::FIELD_SYSTEM_PROMPT,
        "conversationManagerState" => self::FIELD_CONVERSATION_MANAGER_STATE,
        "conversation_manager_state" => self::FIELD_CONVERSATION_MANAGER_STATE,
        "interruptState" => self::FIELD_INTERRUPT_STATE,
        "interrupt_state" => self::FIELD_INTERRUPT_STATE,
        "messages" => self::FIELD_MESSAGES,
        "modelState" => self::FIELD_MODEL_STATE,
        "model_state" => self::FIELD_MODEL_STATE,
    ];

    public string $createdAt;

    /** @var list<string>|null */
    private ?array $selectedFields;

    /**
     * @param list<Message> $messages
     * @param array<string, mixed> $appState
     * @param array<string, mixed> $modelState
     * @param string|list<ContentBlock>|null $systemPrompt
     * @param array<string, mixed> $conversationManagerState
     * @param array<string, mixed> $interruptState
     * @param array<string, mixed> $appData
     * @param list<string>|null $fields
     * @param array<string, mixed>|null $rawData
     */
    public function __construct(
        public array $messages,
        public array $appState,
        public array $modelState,
        public string|array|null $systemPrompt,
        public string $conversationManagerClass,
        public array $conversationManagerState = [],
        public array $interruptState = [],
        public string $scope = self::SCOPE_AGENT,
        public string $schemaVersion = self::SCHEMA_VERSION,
        ?string $createdAt = null,
        public array $appData = [],
        ?array $fields = null,
        private ?array $rawData = null,
    ) {
        $this->createdAt = $createdAt ?? self::utcNowIso();
        $this->selectedFields =
            $fields === null ? null : self::normalizeFields($fields);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            "messages" => array_map(
                static fn(Message $message): array => $message->toArray(),
                $this->messages,
            ),
            "appState" => $this->appState,
            "modelState" => $this->modelState,
            "systemPrompt" => self::serializeSystemPrompt($this->systemPrompt),
            "conversationManagerClass" => $this->conversationManagerClass,
            "conversationManagerState" => $this->conversationManagerState,
            "interruptState" => $this->interruptState,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @param list<string>|null $fields
     * @return array{scope: string, schema_version: string, created_at: string, data: array<string, mixed>, app_data: array<string, mixed>}
     */
    public function toDict(?array $fields = null): array
    {
        $this->validate();

        return [
            "scope" => $this->scope,
            "schema_version" => $this->schemaVersion,
            "created_at" => $this->createdAt,
            "data" => $this->data($fields),
            "app_data" => $this->appData,
        ];
    }

    /**
     * @param list<string>|null $fields
     * @return array{scope: string, schemaVersion: string, createdAt: string, data: array<string, mixed>, appData: array<string, mixed>}
     */
    public function toStorageArray(?array $fields = null): array
    {
        $this->validate();

        return [
            "scope" => $this->scope,
            "schemaVersion" => $this->schemaVersion,
            "createdAt" => $this->createdAt,
            "data" => $this->data($fields),
            "appData" => $this->appData,
        ];
    }

    /**
     * @param list<string>|null $fields
     * @return array<string, mixed>
     */
    public function data(?array $fields = null): array
    {
        if ($this->rawData !== null) {
            if ($fields === null) {
                return $this->rawData;
            }

            $selected = [];
            foreach ($fields as $field) {
                if (array_key_exists($field, $this->rawData)) {
                    $selected[$field] = $this->rawData[$field];
                }
            }

            return $selected;
        }

        $resolvedFields =
            $fields === null ? $this->fields() : self::normalizeFields($fields);
        $data = [];

        foreach ($resolvedFields as $field) {
            $data[$field] = match ($field) {
                self::FIELD_MESSAGES => array_map(
                    static fn(Message $message): array => $message->toArray(),
                    $this->messages,
                ),
                self::FIELD_STATE => $this->appState,
                self::FIELD_CONVERSATION_MANAGER_STATE
                    => $this->conversationManagerState,
                self::FIELD_INTERRUPT_STATE => $this->interruptState,
                self::FIELD_SYSTEM_PROMPT => self::serializeSystemPrompt(
                    $this->systemPrompt,
                ),
                self::FIELD_MODEL_STATE => $this->modelState,
                default => throw new SnapshotException(
                    sprintf("Invalid snapshot field: '%s'.", $field),
                ),
            };
        }

        return $data;
    }

    /** @return list<string> */
    public function fields(): array
    {
        return $this->selectedFields ?? self::ALL_FIELDS;
    }

    public function validate(): void
    {
        if ($this->schemaVersion !== self::SCHEMA_VERSION) {
            throw new SnapshotException(
                sprintf(
                    "Unsupported snapshot schema version: '%s'. Current version: %s",
                    $this->schemaVersion,
                    self::SCHEMA_VERSION,
                ),
            );
        }

        if (!in_array($this->scope, self::VALID_SCOPES, true)) {
            throw new SnapshotException(
                sprintf(
                    "Invalid snapshot scope: '%s'. Valid scopes: %s",
                    $this->scope,
                    implode(", ", self::VALID_SCOPES),
                ),
            );
        }
    }

    /**
     * Return a copy constrained to fields resolved from preset/include/exclude.
     *
     * @param list<string>|null $include
     * @param list<string>|null $exclude
     * @param array<string, mixed>|null $appData
     */
    public function select(
        ?string $preset = null,
        ?array $include = null,
        ?array $exclude = null,
        ?array $appData = null,
    ): self {
        return $this->copyWith(
            appData: $appData ?? $this->appData,
            fields: self::resolveFields($preset, $include, $exclude),
        );
    }

    /** @param list<string> $fields */
    public function withFields(array $fields): self
    {
        return $this->copyWith(fields: self::normalizeFields($fields));
    }

    /** @param array<string, mixed> $appData */
    public function withAppData(array $appData): self
    {
        return $this->copyWith(appData: $appData);
    }

    /**
     * @param list<string>|null $include
     * @param list<string>|null $exclude
     * @param array<string, mixed>|null $appData
     */
    public function forSession(
        ?array $include = null,
        ?array $exclude = null,
        ?array $appData = null,
    ): self {
        return $this->select(
            self::PRESET_SESSION,
            $include,
            $exclude,
            $appData,
        );
    }

    /**
     * @param list<string>|null $include
     * @param list<string>|null $exclude
     * @return list<string>
     */
    public static function resolveFields(
        ?string $preset = null,
        ?array $include = null,
        ?array $exclude = null,
    ): array {
        $fields = [];

        if ($preset !== null) {
            if (!array_key_exists($preset, self::PRESETS)) {
                throw new SnapshotException(
                    sprintf(
                        "Invalid snapshot preset: '%s'. Valid presets: %s",
                        $preset,
                        implode(", ", array_keys(self::PRESETS)),
                    ),
                );
            }

            $fields = self::PRESETS[$preset];
        }

        if ($include !== null) {
            $fields = array_merge($fields, self::normalizeFields($include));
        }

        $fieldSet = array_fill_keys(self::normalizeFields($fields), true);

        if ($exclude !== null) {
            foreach (self::normalizeFields($exclude) as $field) {
                unset($fieldSet[$field]);
            }
        }

        $resolved = [];
        foreach (self::ALL_FIELDS as $field) {
            if (isset($fieldSet[$field])) {
                $resolved[] = $field;
            }
        }

        if ($resolved === []) {
            throw new SnapshotException(
                "No snapshot fields resolved. Provide a preset or at least one field in 'include'.",
            );
        }

        return $resolved;
    }

    /**
     * @param list<string>|null $include
     * @param list<string>|null $exclude
     * @return list<string>
     */
    public static function resolveSnapshotFields(
        ?string $preset = null,
        ?array $include = null,
        ?array $exclude = null,
    ): array {
        return self::resolveFields($preset, $include, $exclude);
    }

    /** @return list<string> */
    public static function allFields(): array
    {
        return self::ALL_FIELDS;
    }

    /** @return array<string, list<string>> */
    public static function presets(): array
    {
        return self::PRESETS;
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        if (
            (array_key_exists("schema_version", $data) ||
                array_key_exists("schemaVersion", $data)) &&
            array_key_exists("data", $data)
        ) {
            return self::fromDict($data);
        }

        return new self(
            messages: self::hydrateMessages($data["messages"] ?? []),
            appState: is_array($data["appState"] ?? null)
                ? $data["appState"]
                : [],
            modelState: is_array($data["modelState"] ?? null)
                ? $data["modelState"]
                : [],
            systemPrompt: self::hydrateSystemPrompt(
                $data["systemPrompt"] ?? null,
            ),
            conversationManagerClass: (string) ($data[
                "conversationManagerClass"
            ] ?? ""),
            conversationManagerState: is_array(
                $data["conversationManagerState"] ?? null,
            )
                ? $data["conversationManagerState"]
                : [],
            interruptState: is_array($data["interruptState"] ?? null)
                ? $data["interruptState"]
                : [],
        );
    }

    /** @param array<string, mixed> $data */
    public static function fromDict(array $data): self
    {
        $snapshotData = $data["data"] ?? [];
        if (!is_array($snapshotData)) {
            throw new SnapshotException("Snapshot data must be an array.");
        }

        $appData = $data["app_data"] ?? ($data["appData"] ?? []);
        if (!is_array($appData)) {
            throw new SnapshotException("Snapshot app_data must be an array.");
        }

        /** @var array<string, mixed> $snapshotData */
        /** @var array<string, mixed> $appData */
        $scope = (string) ($data["scope"] ?? self::SCOPE_AGENT);
        $schemaVersion =
            (string) ($data["schema_version"] ??
                ($data["schemaVersion"] ?? ""));
        $createdAt =
            isset($data["created_at"]) && is_string($data["created_at"])
                ? $data["created_at"]
                : (isset($data["createdAt"]) && is_string($data["createdAt"])
                    ? $data["createdAt"]
                    : null);

        if ($scope === self::SCOPE_MULTI_AGENT) {
            $snapshot = new self(
                messages: [],
                appState: [],
                modelState: [],
                systemPrompt: null,
                conversationManagerClass: "",
                scope: $scope,
                schemaVersion: $schemaVersion,
                createdAt: $createdAt,
                appData: $appData,
                fields: null,
                rawData: $snapshotData,
            );
            $snapshot->validate();

            return $snapshot;
        }

        $snapshot = new self(
            messages: self::hydrateMessages(
                $snapshotData[self::FIELD_MESSAGES] ?? [],
            ),
            appState: is_array($snapshotData[self::FIELD_STATE] ?? null)
                ? $snapshotData[self::FIELD_STATE]
                : [],
            modelState: is_array(
                $snapshotData["model_state"] ??
                    ($snapshotData["modelState"] ?? null),
            )
                ? (array) ($snapshotData["model_state"] ??
                    $snapshotData["modelState"])
                : [],
            systemPrompt: array_key_exists(
                self::FIELD_SYSTEM_PROMPT,
                $snapshotData,
            )
                ? self::hydrateSystemPrompt(
                    $snapshotData[self::FIELD_SYSTEM_PROMPT],
                )
                : null,
            conversationManagerClass: (string) ($snapshotData[
                "conversation_manager_class"
            ] ??
                ($snapshotData["conversationManagerClass"] ?? "")),
            conversationManagerState: is_array(
                $snapshotData[self::FIELD_CONVERSATION_MANAGER_STATE] ??
                    ($snapshotData["conversationManagerState"] ?? null),
            )
                ? (array) ($snapshotData[
                    self::FIELD_CONVERSATION_MANAGER_STATE
                ] ?? $snapshotData["conversationManagerState"])
                : [],
            interruptState: is_array(
                $snapshotData[self::FIELD_INTERRUPT_STATE] ??
                    ($snapshotData["interruptState"] ?? null),
            )
                ? (array) ($snapshotData[self::FIELD_INTERRUPT_STATE] ??
                    $snapshotData["interruptState"])
                : [],
            scope: $scope,
            schemaVersion: $schemaVersion,
            createdAt: $createdAt,
            appData: $appData,
            fields: self::fieldsPresentInData($snapshotData),
        );
        $snapshot->validate();

        return $snapshot;
    }

    /**
     * @param string|list<ContentBlock>|null $systemPrompt
     * @return string|list<array<string, mixed>>|null
     */
    private static function serializeSystemPrompt(
        string|array|null $systemPrompt,
    ): string|array|null {
        if (!is_array($systemPrompt)) {
            return $systemPrompt;
        }

        return array_values(
            array_map(
                static fn(ContentBlock $block): array => $block->toArray(),
                $systemPrompt,
            ),
        );
    }

    /**
     * @param mixed $systemPrompt
     * @return string|list<ContentBlock>|null
     */
    private static function hydrateSystemPrompt(
        mixed $systemPrompt,
    ): string|array|null {
        if (is_string($systemPrompt) || $systemPrompt === null) {
            return $systemPrompt;
        }

        if (!is_array($systemPrompt)) {
            throw new \InvalidArgumentException(
                "Snapshot system prompt must be null, a string, or a content block list.",
            );
        }

        $blocks = [];
        foreach ($systemPrompt as $block) {
            if (!is_array($block)) {
                continue;
            }
            $blocks[] = ContentBlockFactory::fromArray($block);
        }

        return $blocks;
    }

    /**
     * @param mixed $messages
     * @return list<Message>
     */
    private static function hydrateMessages(mixed $messages): array
    {
        if (!is_array($messages)) {
            return [];
        }

        $hydrated = [];
        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            /** @var array{role: string, content: list<array<string, mixed>>, metadata?: array<string, mixed>} $message */
            $hydrated[] = Message::fromSavedArray($message);
        }

        return $hydrated;
    }

    /**
     * @param list<string> $fields
     * @return list<string>
     */
    private static function normalizeFields(array $fields): array
    {
        $fieldSet = [];
        foreach ($fields as $field) {
            $fieldSet[self::normalizeField($field)] = true;
        }

        $normalized = [];
        foreach (self::ALL_FIELDS as $field) {
            if (isset($fieldSet[$field])) {
                $normalized[] = $field;
            }
        }

        return $normalized;
    }

    private static function normalizeField(string $field): string
    {
        $normalized = self::FIELD_ALIASES[$field] ?? $field;
        if (!in_array($normalized, self::ALL_FIELDS, true)) {
            throw new SnapshotException(
                sprintf(
                    "Invalid snapshot field: '%s'. Valid fields: %s",
                    $field,
                    implode(", ", self::ALL_FIELDS),
                ),
            );
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function fieldsPresentInData(array $data): array
    {
        $fields = [];
        foreach (self::ALL_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed>|null $appData
     */
    public static function multiAgent(
        string $orchestratorId,
        array $state = [],
        ?array $appData = null,
    ): self {
        // Upstream always embeds the serialized orchestrator state under `state`, even
        // when it is empty, so loaders can rely on the key being present.
        $data = ["orchestratorId" => $orchestratorId, "state" => $state];

        return new self(
            messages: [],
            appState: [],
            modelState: [],
            systemPrompt: null,
            conversationManagerClass: "",
            scope: self::SCOPE_MULTI_AGENT,
            appData: $appData ?? [],
            rawData: $data,
        );
    }

    /**
     * @param array<string, mixed>|null $appData
     * @param list<string>|null $fields
     */
    private function copyWith(
        ?array $appData = null,
        ?array $fields = null,
    ): self {
        return new self(
            messages: $this->messages,
            appState: $this->appState,
            modelState: $this->modelState,
            systemPrompt: $this->systemPrompt,
            conversationManagerClass: $this->conversationManagerClass,
            conversationManagerState: $this->conversationManagerState,
            interruptState: $this->interruptState,
            scope: $this->scope,
            schemaVersion: $this->schemaVersion,
            createdAt: $this->createdAt,
            appData: $appData ?? $this->appData,
            fields: $fields ?? $this->selectedFields,
            rawData: $this->rawData,
        );
    }

    private static function utcNowIso(): string
    {
        return new \DateTimeImmutable("now", new \DateTimeZone("UTC"))->format(
            "Y-m-d\TH:i:s.u\Z",
        );
    }
}
