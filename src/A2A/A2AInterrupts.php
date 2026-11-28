<?php

declare(strict_types=1);

namespace Strands\A2A;

use Stringable;
use Strands\Interrupt\Interrupt;
use Strands\Messages\ContentBlock;
use Strands\Messages\JsonBlock;
use Strands\Support\Json;

/**
 * Shared A2A wire contract for the interrupt round trip.
 *
 * Inbound: a client resumes a task parked in `input_required` by sending a DataPart whose payload
 * mirrors the Strands `InterruptResponseContent` type verbatim:
 *
 *     {"kind": "data", "data": {"interruptResponse": {"interruptId": "<id>", "response": <any>}}}
 *
 * Recognition is deliberately narrow: only that explicit top-level key is treated as a resume, so
 * an ordinary DataPart still reaches the generic content path unchanged.
 *
 * Outbound: an `input_required` status message keeps its human-readable TextPart first and appends
 * a DataPart advertising each parked interrupt under A2AInterrupts::ADVERTISEMENT_KEY, since ids
 * are generated server-side and a client can only answer an interrupt whose id reaches it.
 */
final class A2AInterrupts
{
    /** DataPart key identifying a Strands interrupt response on the wire. */
    public const RESPONSE_KEY = "interruptResponse";

    /** DataPart key under which an input_required status message advertises parked interrupts. */
    public const ADVERTISEMENT_KEY = "interrupts";

    /**
     * Read only the explicit advertisement in an input_required status message.
     *
     * Unlike ordinary structured content, malformed advertisements must not supply ambiguous
     * resume ids. Validate the entire advertisement before returning any interrupts.
     *
     * @return list<Interrupt>
     */
    public static function fromStatus(mixed $status): array
    {
        if (!is_array($status) || !self::isInputRequired($status["state"] ?? null)) {
            return [];
        }

        $message = $status["message"] ?? null;
        $interrupts = [];
        $seenIds = [];
        foreach (self::advertisedDataParts($message) as $part) {
            $entries = $part["data"][self::ADVERTISEMENT_KEY];
            if (!is_array($entries) || !array_is_list($entries)) {
                throw new \UnexpectedValueException("A2A advertised interrupts must be a list.");
            }

            foreach ($entries as $entry) {
                if (
                    !is_array($entry) ||
                    !is_string($entry["interruptId"] ?? null) || $entry["interruptId"] === "" ||
                    !is_string($entry["name"] ?? null) || $entry["name"] === "" ||
                    !array_key_exists("reason", $entry)
                ) {
                    throw new \UnexpectedValueException("Malformed A2A interrupt advertisement.");
                }

                $id = $entry["interruptId"];
                if (isset($seenIds[$id])) {
                    throw new \UnexpectedValueException("Duplicate A2A advertised interrupt id: " . $id);
                }

                $seenIds[$id] = true;
                $interrupts[] = new Interrupt($id, $entry["name"], $entry["reason"]);
            }
        }

        return $interrupts;
    }

    /** @return list<array{kind: 'data', data: array<string, mixed>}> */
    public static function advertisedDataParts(mixed $message): array
    {
        $parts = is_array($message) ? ($message["parts"] ?? null) : null;
        if (!is_array($parts)) {
            return [];
        }

        $advertisements = [];
        foreach ($parts as $part) {
            if (!is_array($part) || ($part["kind"] ?? null) !== "data") {
                continue;
            }

            $data = $part["data"] ?? null;
            if (is_array($data) && array_key_exists(self::ADVERTISEMENT_KEY, $data)) {
                /** @var array<string, mixed> $data */
                $advertisements[] = ["kind" => "data", "data" => $data];
            }
        }

        return $advertisements;
    }

    public static function isInputRequired(mixed $state): bool
    {
        return is_string($state) && strtolower(
            str_replace(["TASK_STATE_", "_"], ["", "-"], $state),
        ) === "input-required";
    }

    /**
     * Extract interrupt responses from the content blocks of an inbound message.
     *
     * @param list<ContentBlock> $blocks
     * @return list<array{interruptId: string, response: mixed}>|null the extracted responses, or
     *         null when no interrupt-response part is present and generic content applies
     */
    public static function resumeResponses(array $blocks): ?array
    {
        $responses = [];
        $seenIds = [];
        $unrelatedBlocks = 0;

        foreach ($blocks as $block) {
            if (
                !$block instanceof JsonBlock ||
                !is_array($block->json) ||
                !array_key_exists(self::RESPONSE_KEY, $block->json)
            ) {
                $unrelatedBlocks++;

                continue;
            }

            $payload = $block->json[self::RESPONSE_KEY];
            if (!is_array($payload)) {
                throw new InvalidParamsException(
                    "'interruptResponse' must be an object with 'interruptId' and 'response'",
                );
            }

            $interruptId = $payload["interruptId"] ?? null;
            if (!is_string($interruptId) || $interruptId === "") {
                throw new InvalidParamsException(
                    "Interrupt response is missing a non-empty 'interruptId'",
                );
            }

            // `Interrupt.response` of null means "not yet answered", so a null answer would leave
            // the interrupt unsatisfied and re-raise it — the client would see an identical
            // input_required and no error. Falsy answers such as false are fine.
            if (!array_key_exists("response", $payload) || $payload["response"] === null) {
                throw new InvalidParamsException(
                    sprintf(
                        "Interrupt response for '%s' must provide a non-null 'response'",
                        $interruptId,
                    ),
                );
            }

            // Two answers for one interrupt are ambiguous; reject rather than silently choosing one.
            if (isset($seenIds[$interruptId])) {
                throw new InvalidParamsException(
                    sprintf("Duplicate interrupt response for '%s'", $interruptId),
                );
            }

            $seenIds[$interruptId] = true;
            $responses[] = [
                "interruptId" => $interruptId,
                "response" => $payload["response"],
            ];
        }

        if ($responses === []) {
            return null;
        }

        // The agent resumes from interrupt responses alone; delivering both would mean dropping the
        // conversational content, which is exactly the silent behavior the resume path must avoid.
        if ($unrelatedBlocks !== 0) {
            throw new InvalidParamsException(
                "A message carrying interrupt responses must not contain other content parts",
            );
        }

        return $responses;
    }

    /**
     * The human-readable prose carried first in an input_required status message.
     *
     * @param list<Interrupt> $interrupts
     */
    public static function requiresInputText(array $interrupts): string
    {
        $descriptions = [];
        foreach ($interrupts as $interrupt) {
            $description = "- " . $interrupt->name;
            if ($interrupt->reason) {
                $description .= ": " . self::stringable($interrupt->reason);
            }

            $descriptions[] = $description;
        }

        if ($descriptions === []) {
            return "Agent requires additional input to continue";
        }

        return "Agent requires input:\n" . implode("\n", $descriptions);
    }

    /**
     * The DataPart advertising parked interrupts; empty when there is nothing to advertise.
     *
     * @param list<Interrupt> $interrupts
     * @return list<array<string, mixed>>
     */
    public static function advertisementParts(array $interrupts): array
    {
        if ($interrupts === []) {
            return [];
        }

        $pendingInterrupts = [];
        foreach ($interrupts as $interrupt) {
            $pendingInterrupts[] = [
                "interruptId" => $interrupt->id,
                "name" => $interrupt->name,
                "reason" => self::jsonable($interrupt->reason),
            ];
        }

        return [
            [
                "kind" => "data",
                "data" => [self::ADVERTISEMENT_KEY => $pendingInterrupts],
            ],
        ];
    }

    /**
     * Return a value unchanged when it can cross the JSON-RPC boundary, else its string form.
     *
     * An interrupt reason is arbitrary user data. A value the transport cannot encode would
     * otherwise surface only while serializing the response, long after the interrupt details are
     * assembled.
     */
    public static function jsonable(mixed $value): mixed
    {
        try {
            Json::encode($value);
        } catch (\Throwable) {
            return self::stringFallback($value);
        }

        return $value;
    }

    private static function stringable(mixed $value): string
    {
        $jsonable = self::jsonable($value);
        if (is_string($jsonable)) {
            return $jsonable;
        }

        return Json::stringify($jsonable);
    }

    private static function stringFallback(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        if (is_object($value)) {
            return $value::class;
        }

        return "";
    }
}
