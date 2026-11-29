<?php

declare(strict_types=1);

namespace Strands\BackgroundTasks;

use Strands\Interrupt\Interrupt;
use Strands\Messages\ContentBlock;
use Strands\Messages\ContentBlockFactory;

final readonly class BackgroundTask implements \JsonSerializable
{
    /**
     * @param list<ContentBlock>|null $content
     * @param array{type: 'tool_error'|'execution_error'|'timeout', message: string}|null $error
     * @param list<Interrupt> $interrupts
     */
    public function __construct(
        public string $id,
        public string $toolUseId,
        public string $toolName,
        public TaskStatus $status,
        public string $createdAt,
        public string $updatedAt,
        public ?array $content = null,
        public ?array $error = null,
        public array $interrupts = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $data = [
            'task_id' => $this->id,
            'tool_use_id' => $this->toolUseId,
            'tool_name' => $this->toolName,
            'status' => $this->status->value,
            'created_at' => $this->createdAt,
            'last_updated_at' => $this->updatedAt,
        ];
        if ($this->content !== null) {
            $data['result'] = ['content' => array_map(static fn (ContentBlock $block): array => $block->toArray(), $this->content)];
        }
        if ($this->error !== null) {
            $data['error'] = $this->error;
        }
        if ($this->interrupts !== []) {
            $data['interrupts'] = array_map(static fn (Interrupt $interrupt): array => [
                'id' => $interrupt->id,
                'name' => $interrupt->name,
                'reason' => $interrupt->reason,
                'source' => str_contains($interrupt->id, ':middleware_') ? 'middleware' : 'tool',
            ], $this->interrupts);
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $required = ['task_id', 'tool_use_id', 'tool_name', 'status', 'created_at', 'last_updated_at'];
        $strings = [];
        foreach ($required as $field) {
            $value = $data[$field] ?? null;
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Background task snapshot requires ' . $field . '.');
            }
            $strings[] = $value;
        }
        [$id, $toolUseId, $toolName, $status, $createdAt, $updatedAt] = $strings;
        $content = $data['result']['content'] ?? null;
        $blocks = null;
        if (is_array($content)) {
            $blocks = [];
            foreach ($content as $block) {
                if (!is_array($block)) {
                    throw new \InvalidArgumentException('Invalid background task result content.');
                }
                $blocks[] = ContentBlockFactory::fromSavedArray($block);
            }
        }
        $error = $data['error'] ?? null;
        $type = is_array($error) ? ($error['type'] ?? null) : null;
        $message = is_array($error) ? ($error['message'] ?? null) : null;
        $failure = is_string($message) && ($type === 'tool_error' || $type === 'execution_error' || $type === 'timeout')
            ? ['type' => $type, 'message' => $message] : null;

        $interrupts = [];
        $savedInterrupts = $data['interrupts'] ?? [];
        if (is_array($savedInterrupts)) {
            foreach ($savedInterrupts as $interrupt) {
                if (is_array($interrupt)) {
                    $interrupts[] = Interrupt::fromArray($interrupt);
                }
            }
        }

        return new self($id, $toolUseId, $toolName, TaskStatus::from($status), $createdAt, $updatedAt, $blocks, $failure, $interrupts);
    }
}
