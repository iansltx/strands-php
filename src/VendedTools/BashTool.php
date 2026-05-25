<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Generator;
use Strands\Messages\TextBlock;
use Strands\Messages\ToolResultBlock;
use Strands\Tools\Tool;
use Strands\Tools\ToolContext;
use Strands\Tools\ToolSpec;
use Strands\Tools\ToolStreamEvent;

final readonly class BashTool implements Tool
{
    /** @param list<string> $allowedCommands */
    public function __construct(private array $allowedCommands = [], private int $timeoutSeconds = 10)
    {
    }

    public function name(): string
    {
        return 'bash';
    }

    public function description(): string
    {
        return 'Run an allowed shell command and return its output.';
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec($this->name(), $this->description(), [
            'type' => 'object',
            'required' => ['command'],
            'properties' => ['command' => ['type' => 'string']],
        ]);
    }

    /** @return Generator<int, ToolStreamEvent, mixed, ToolResultBlock> */
    public function stream(ToolContext $context): Generator
    {
        yield from [];
        $input = is_array($context->toolUse->input) ? $context->toolUse->input : [];
        $command = (string) ($input['command'] ?? '');
        if ($command === '') {
            return new ToolResultBlock($context->toolUse->toolUseId, 'error', [new TextBlock('Error: command is required.')]);
        }
        if ($this->allowedCommands !== [] && !in_array(strtok($command, ' ') ?: $command, $this->allowedCommands, true)) {
            return new ToolResultBlock($context->toolUse->toolUseId, 'error', [new TextBlock('Error: command is not allowed.')]);
        }

        $descriptorSpec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptorSpec, $pipes);
        if (!is_resource($process)) {
            return new ToolResultBlock($context->toolUse->toolUseId, 'error', [new TextBlock('Error: unable to start command.')]);
        }
        $deadline = time() + $this->timeoutSeconds;
        while (time() <= $deadline) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(10_000);
        }
        $status = proc_get_status($process);
        if ($status['running']) {
            proc_terminate($process);
        }
        $stdout = isset($pipes[1]) && is_resource($pipes[1]) ? stream_get_contents($pipes[1]) : '';
        $stderr = isset($pipes[2]) && is_resource($pipes[2]) ? stream_get_contents($pipes[2]) : '';
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $exitCode = proc_close($process);
        $output = trim((string) $stdout . ((string) $stderr !== '' ? "\n" . (string) $stderr : ''));

        return new ToolResultBlock($context->toolUse->toolUseId, $exitCode === 0 ? 'success' : 'error', [new TextBlock($output)]);
    }
}
