<?php

/**
 * Derived from strands-py/src/strands/models/_native_output.py (Apache-2.0).
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 */

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\Exception\RequestException;
use Strands\Support\Json;
use Strands\Tools\StructuredOutputTool;
use Strands\Tools\ToolChoice;

/** @internal Negotiates the strongest structured response a provider and schema can use. */
final class StructuredOutputNegotiator
{
    /** @var array<string, array<string, true>> */
    private static array $rejectedModels = [];

    /** @var array<string, true> */
    private static array $rejectedSchemas = [];

    private readonly string $modelKey;
    private readonly string $schemaKey;
    /** @var array<string, mixed>|null */
    public readonly ?array $nativeSchema;

    public function __construct(string $provider, Model $model, private readonly StructuredOutputRequest $request)
    {
        $this->modelKey = $provider . '/' . ($model->modelId() ?? '');
        $this->schemaKey = $this->modelKey . ':' . hash('sha256', Json::encode($request->schema));
        $this->nativeSchema = NativeOutputSchema::convert($request->schema);
    }

    /** @return non-empty-list<StructuredOutputMechanism> */
    public function attempts(?ToolChoice $choice, ModelCapabilities $capabilities): array
    {
        $rejected = self::$rejectedModels[$this->modelKey] ?? [];
        $attempts = [];
        if (
            $choice !== null && in_array($choice->type, ['tool', 'any'], true)
            && $capabilities->forcedToolChoice !== false && !isset($rejected['forced'])
        ) {
            $attempts[] = StructuredOutputMechanism::Forced;
        }
        if (
            $this->nativeSchema !== null && $capabilities->nativeStructuredOutput !== false
            && !isset($rejected['native']) && !isset(self::$rejectedSchemas[$this->schemaKey])
        ) {
            $attempts[] = StructuredOutputMechanism::Native;
        }
        $attempts[] = StructuredOutputMechanism::Auto;

        return $attempts;
    }

    public function options(StreamOptions $options, StructuredOutputMechanism $mechanism): StreamOptions
    {
        $specs = $options->toolSpecs;
        if (!in_array(StructuredOutputTool::NAME, array_column($specs, 'name'), true)) {
            $specs[] = (new StructuredOutputTool($this->request->schema))->spec();
        }

        return $options->withTools($specs, $mechanism === StructuredOutputMechanism::Forced ? $options->toolChoice : ToolChoice::auto());
    }

    public function recordRejection(StructuredOutputMechanism $mechanism, \Throwable $error): bool
    {
        $response = $error instanceof RequestException ? $error->getResponse() : null;
        if ($response !== null && $response->getStatusCode() !== 400) {
            return false;
        }
        $body = (string) $response?->getBody();
        $decoded = json_decode($body, true);
        $detail = $decoded['error']['message'] ?? $decoded['message'] ?? $body;
        $message = strtolower($error->getMessage() . ' ' . (is_string($detail) ? $detail : $body));
        $modelRejections = match ($mechanism) {
            StructuredOutputMechanism::Forced => ['tool_choice: type "tool" and "any" are not supported', "doesn't support the toolconfig.toolchoice"],
            StructuredOutputMechanism::Native => ["doesn't support the outputconfig field", 'output_config.format: extra inputs are not permitted'],
            StructuredOutputMechanism::Auto => [],
        };
        if (array_any($modelRejections, static fn (string $reason): bool => str_contains($message, $reason))) {
            self::$rejectedModels[$this->modelKey][$mechanism->value] = true;
            return true;
        }
        if (
            $mechanism === StructuredOutputMechanism::Native && array_any([
            'output_config.format.schema', 'schemas contains too many', 'schema is too complex',
            'citations cannot be enabled when output format is set',
            ], static fn (string $reason): bool => str_contains($message, $reason))
        ) {
            self::$rejectedSchemas[$this->schemaKey] = true;
            return true;
        }

        return false;
    }
}
