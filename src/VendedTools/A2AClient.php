<?php

declare(strict_types=1);

namespace Strands\VendedTools;

use Strands\A2A\A2AAgent;
use Strands\A2A\A2ARemoteConfig;
use Strands\A2A\TaskResult;
use Strands\Agent\AgentResult;
use Strands\Messages\Message;
use Strands\Tools\FunctionTool;
use Strands\Tools\Tool;

/**
 * A2A client tool for communicating with remote A2A-protocol agents.
 *
 * Ported from the upstream `make_a2a_client` factory. The tool is a stateless shim over
 * {@see A2AAgent}: a fresh agent is constructed on every call so the tool carries no session
 * state between invocations. Two operations are exposed — `discover` fetches an agent card from
 * an endpoint, `send_message` sends a text message and returns the response — and only endpoints
 * on the developer-set allowlist are reachable.
 *
 * Adaptation note: upstream's per-endpoint `(url, ClientConfig)` tuple carries httpx wiring and
 * per-endpoint auth for the `a2a` SDK. This port has no separate client-config type, so the PHP
 * analogue is a bare URL string or a ready {@see A2ARemoteConfig}, the value object that already
 * owns the Guzzle client, headers, protocol version, and card path.
 */
final class A2AClient
{
    public const DEFAULT_NAME = 'a2a_client';

    /** Description for the a2a_client tool. */
    public const DESCRIPTION =
        'Interacts with remote A2A (Agent-to-Agent) protocol agents. '
        . "Use operation='discover' to fetch an agent card from an endpoint. "
        . "Use operation='send_message' to send a message and receive a response. "
        . 'Only the listed endpoints are permitted.';

    /** The operation union accepted by the a2a_client tool. */
    private const OPERATIONS = ['discover', 'send_message'];

    /** Task state that counts as a completed remote turn. */
    private const COMPLETED_TASK_STATE = 'completed';

    /** Task-state prefix the A2A wire protocol uses. */
    private const TASK_STATE_PREFIX = 'TASK_STATE_';

    /**
     * @param list<string|A2ARemoteConfig> $allowedEndpoints Permitted base URLs. Each entry is
     *   either a bare URL string (no custom config) or an {@see A2ARemoteConfig} for
     *   per-endpoint authentication. Any endpoint not on this list is rejected before a network
     *   connection is made.
     * @param array<string, string> $headers Per-endpoint request headers applied to endpoints
     *   supplied as bare URL strings.
     */
    public static function make(
        string $name = self::DEFAULT_NAME,
        ?string $description = null,
        array $allowedEndpoints = [],
        array $headers = [],
    ): Tool {
        if ($allowedEndpoints === []) {
            throw new \InvalidArgumentException(
                'allowed_endpoints must contain at least one endpoint',
            );
        }

        $endpoints = self::normalizeEndpoints($allowedEndpoints, $headers);
        $resolvedDescription = $description ?? sprintf(
            '%s Permitted endpoints: %s.',
            self::DESCRIPTION,
            implode(', ', array_keys(self::sortedEndpoints(array_keys($endpoints)))),
        );

        return new FunctionTool(
            $name,
            $resolvedDescription,
            [
                'type' => 'object',
                'properties' => [
                    'operation' => [
                        'type' => 'string',
                        'enum' => self::OPERATIONS,
                        'description' => 'Action to perform — ``discover`` to fetch the agent card, '
                            . 'or ``send_message`` to send a text message and receive a response.',
                    ],
                    'endpoint' => [
                        'type' => 'string',
                        'description' => 'Base URL of the target A2A agent.',
                    ],
                    'message' => [
                        'type' => 'string',
                        'description' => 'Text to send to the agent. Required when ``operation`` is '
                            . '``send_message``; ignored otherwise.',
                    ],
                ],
                'required' => ['operation', 'endpoint'],
            ],
            static function (array $input) use ($endpoints): array {
                $endpoint = $input['endpoint'] ?? null;
                if (!is_string($endpoint)) {
                    throw self::notAllowed(is_scalar($endpoint) ? (string) $endpoint : null, array_keys($endpoints));
                }

                $config = $endpoints[$endpoint] ?? null;
                if (!$config instanceof A2ARemoteConfig) {
                    throw self::notAllowed($endpoint, array_keys($endpoints));
                }

                $operation = $input['operation'] ?? null;
                $agent = A2AAgent::fromRemoteConfig($config);

                if ($operation === 'discover') {
                    return self::discover($agent, $endpoint);
                }

                if ($operation === 'send_message') {
                    $message = $input['message'] ?? null;
                    if (!is_string($message) || $message === '') {
                        throw new A2AClientToolError(
                            "'message' is required for send_message operation",
                        );
                    }

                    return self::sendMessage($agent, $endpoint, $message);
                }

                throw new A2AClientToolError(
                    sprintf('Unknown operation: %s', var_export($operation, true)),
                );
            },
        );
    }

    /**
     * Convert the user-facing list into an internal endpoint to config mapping.
     *
     * @param list<string|A2ARemoteConfig> $entries
     * @param array<string, string> $headers
     * @return array<string, A2ARemoteConfig>
     */
    private static function normalizeEndpoints(array $entries, array $headers): array
    {
        $endpoints = [];
        foreach ($entries as $entry) {
            if ($entry instanceof A2ARemoteConfig) {
                $endpoints[$entry->endpoint] = $entry;
                continue;
            }

            if (!is_string($entry)) {
                throw new \TypeError(
                    sprintf(
                        'Each allowed endpoint must be a string URL or (str, ClientConfig) tuple, got %s',
                        get_debug_type($entry),
                    ),
                );
            }

            $endpoints[$entry] = new A2ARemoteConfig(
                endpoint: $entry,
                headers: $headers,
            );
        }

        return $endpoints;
    }

    /**
     * Fetch the agent card and return it as a tool payload.
     *
     * @return array<string, mixed>
     */
    private static function discover(A2AAgent $agent, string $endpoint): array
    {
        try {
            $card = $agent->agentCard();
        } catch (\Throwable $exception) {
            throw new A2AClientToolError(
                sprintf(
                    'Failed to discover agent card at %s: %s',
                    var_export($endpoint, true),
                    $exception->getMessage(),
                ),
                0,
                $exception,
            );
        }

        return $card->jsonSerialize();
    }

    /**
     * Send a message and unwrap the remote turn.
     *
     * The A2A task state travels on the task result metadata; anything other than `completed` is
     * surfaced as an error carrying the remote agent's own explanation.
     *
     * @return array<string, mixed>
     */
    private static function sendMessage(A2AAgent $agent, string $endpoint, string $text): array
    {
        try {
            $result = $agent->invokeTask($text);
        } catch (\Throwable $exception) {
            throw new A2AClientToolError(
                sprintf(
                    'Failed to send message to %s: %s',
                    var_export($endpoint, true),
                    $exception->getMessage(),
                ),
                0,
                $exception,
            );
        }

        $taskState = self::taskState($result);
        if ($taskState !== null && $taskState !== self::COMPLETED_TASK_STATE) {
            throw new A2AClientToolError(
                rtrim(
                    sprintf(
                        "Remote agent at %s did not complete: task state is '%s'. %s",
                        var_export($endpoint, true),
                        $taskState,
                        $result->text,
                    ),
                ),
            );
        }

        return ['message' => self::message($result)];
    }

    /**
     * Normalize the wire task state to the lowercase form the client compares against.
     *
     * `TASK_STATE_INPUT_REQUIRED` becomes `input-required`, matching the spelling the upstream
     * agent records in its result state.
     */
    private static function taskState(TaskResult $result): ?string
    {
        $raw = $result->metadata['a2aTaskState'] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        return str_replace('_', '-', strtolower(str_replace(self::TASK_STATE_PREFIX, '', $raw)));
    }

    /** @return array<string, mixed> */
    private static function message(TaskResult $result): array
    {
        $agentResult = $result->agentResult;

        return $agentResult instanceof AgentResult
            ? $agentResult->lastMessage->toArray()
            : Message::assistant($result->text)->toArray();
    }

    /** @param list<string> $allowed */
    private static function notAllowed(?string $endpoint, array $allowed): A2AClientToolError
    {
        return new A2AClientToolError(
            sprintf(
                "Endpoint '%s' is not in the allowed endpoints list. Permitted endpoints: %s",
                $endpoint ?? '',
                self::renderEndpoints($allowed),
            ),
        );
    }

    /**
     * Render a list of endpoints the way Python renders `sorted(endpoints_map)` inside an
     * f-string, so the upstream message shape survives the port.
     *
     * @param list<string> $endpoints
     */
    private static function renderEndpoints(array $endpoints): string
    {
        $sorted = self::sortedEndpoints($endpoints);

        $rendered = [];
        foreach (array_keys($sorted) as $endpoint) {
            $rendered[] = sprintf("'%s'", $endpoint);
        }

        return '[' . implode(', ', $rendered) . ']';
    }

    /**
     * @param list<string> $endpoints
     * @return array<string, true>
     */
    private static function sortedEndpoints(array $endpoints): array
    {
        $sorted = array_fill_keys($endpoints, true);
        ksort($sorted);

        return $sorted;
    }
}
