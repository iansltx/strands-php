<?php

declare(strict_types=1);

namespace Strands\Tools;

use Strands\Support\Json;

final class SchemaValidator
{
    private const MAX_SCHEMA_DEPTH = 64;

    private const COMPOSITION_KEYWORDS = ["anyOf", "oneOf", "allOf", "not"];

    /**
     * Minimal JSON Schema validation for common tool schemas. Supports object required/properties and scalar types.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $schema
     */
    public static function validate(array $input, array $schema): ?string
    {
        $type = $schema["type"] ?? "object";
        $isObjectSchema =
            $type === "object" ||
            (is_array($type) && in_array("object", $type, true));
        if (!$isObjectSchema && !self::hasCompositionKeyword($schema)) {
            return null;
        }

        return self::validateValue($input, $schema, "input");
    }

    /**
     * Validate a value against the subset of JSON Schema used by tools and structured output.
     *
     * @param array<string, mixed> $schema
     */
    public static function validateValue(
        mixed $value,
        array $schema,
        string $path = "value",
    ): ?string {
        if (isset($schema["anyOf"]) && is_array($schema["anyOf"])) {
            return self::validateAnyOf(
                $value,
                array_values($schema["anyOf"]),
                $path,
            );
        }

        if (isset($schema["oneOf"]) && is_array($schema["oneOf"])) {
            return self::validateAnyOf(
                $value,
                array_values($schema["oneOf"]),
                $path,
            );
        }

        if (isset($schema["allOf"]) && is_array($schema["allOf"])) {
            foreach ($schema["allOf"] as $subschema) {
                if (!is_array($subschema)) {
                    continue;
                }

                /** @var array<string, mixed> $subschema */
                $error = self::validateValue($value, $subschema, $path);
                if ($error !== null) {
                    return $error;
                }
            }
        }

        if (isset($schema["not"]) && is_array($schema["not"])) {
            /** @var array<string, mixed> $notSchema */
            $notSchema = $schema["not"];
            if (self::validateValue($value, $notSchema, $path) === null) {
                return sprintf(
                    "%s must not match the disallowed schema.",
                    self::label($path),
                );
            }
        }

        if (
            isset($schema["enum"]) &&
            is_array($schema["enum"]) &&
            !in_array($value, $schema["enum"], true)
        ) {
            return sprintf(
                "%s must be one of %s.",
                self::label($path),
                Json::encode($schema["enum"]),
            );
        }

        $type = $schema["type"] ?? null;
        if (is_array($type)) {
            $lastError = null;
            foreach ($type as $candidateType) {
                if (!is_string($candidateType)) {
                    continue;
                }

                $candidateSchema = $schema;
                $candidateSchema["type"] = $candidateType;
                $error = self::validateValue($value, $candidateSchema, $path);
                if ($error === null) {
                    return null;
                }
                $lastError = $error;
            }

            return $lastError ??
                sprintf(
                    "%s does not match any allowed type.",
                    self::label($path),
                );
        }

        if (is_string($type) && !self::matchesType($value, $type)) {
            return sprintf("%s must be of type %s.", self::label($path), $type);
        }

        if ($type === "object") {
            return self::validateObject($value, $schema, $path);
        }

        if ($type === "array") {
            return self::validateArray($value, $schema, $path);
        }

        return null;
    }

    /**
     * Normalize a JSON Schema object so tool specs always have the SDK's expected shape.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function normalizeSchema(array $schema): array
    {
        return self::normalizeSchemaAtDepth($schema, 0);
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function normalizeSchemaAtDepth(array $schema, int $depth): array
    {
        self::assertSchemaDepth($depth);
        $normalized = $schema;
        $normalized["type"] ??= "object";
        $type = $normalized["type"];

        if (
            $type === "object" ||
            (is_array($type) && in_array("object", $type, true))
        ) {
            if (
                !isset($normalized["properties"]) ||
                !is_array($normalized["properties"])
            ) {
                $normalized["properties"] = [];
            }

            if (
                !isset($normalized["required"]) ||
                !is_array($normalized["required"])
            ) {
                $normalized["required"] = [];
            }

            /** @var array<mixed> $properties */
            $properties = $normalized["properties"];
            foreach ($properties as $propertyName => $propertyDefinition) {
                if (!is_string($propertyName)) {
                    continue;
                }

                $properties[$propertyName] = self::normalizePropertyAtDepth(
                    $propertyName,
                    $propertyDefinition,
                    $depth + 1,
                );
            }
            $normalized["properties"] = $properties;
        }

        if (
            $type === "array" ||
            (is_array($type) && in_array("array", $type, true))
        ) {
            if (isset($normalized["items"])) {
                $normalized["items"] = self::normalizePropertyAtDepth(
                    "item",
                    $normalized["items"],
                    $depth + 1,
                );
            }
        }

        foreach (["anyOf", "oneOf", "allOf"] as $keyword) {
            if (
                !isset($normalized[$keyword]) ||
                !is_array($normalized[$keyword])
            ) {
                continue;
            }

            $subschemas = [];
            foreach ($normalized[$keyword] as $subschema) {
                $subschemas[] = is_array($subschema)
                    ? self::normalizePropertyAtDepth("option", $subschema, $depth + 1)
                    : $subschema;
            }
            $normalized[$keyword] = $subschemas;
        }

        return $normalized;
    }

    /**
     * Normalize a single JSON Schema property definition.
     *
     * @return array<string, mixed>
     */
    public static function normalizeProperty(
        string $propertyName,
        mixed $propertyDefinition,
    ): array {
        return self::normalizePropertyAtDepth($propertyName, $propertyDefinition, 0);
    }

    /** @return array<string, mixed> */
    private static function normalizePropertyAtDepth(
        string $propertyName,
        mixed $propertyDefinition,
        int $depth,
    ): array {
        self::assertSchemaDepth($depth);
        if (!is_array($propertyDefinition)) {
            return [
                "type" => "string",
                "description" => sprintf("Property %s", $propertyName),
            ];
        }

        /** @var array<string, mixed> $normalizedProperty */
        $normalizedProperty = $propertyDefinition;

        if (array_key_exists('$ref', $normalizedProperty)) {
            return $normalizedProperty;
        }

        $type = $normalizedProperty["type"] ?? null;
        $hasProperties =
            isset($normalizedProperty["properties"]) &&
            is_array($normalizedProperty["properties"]);
        if (
            ($type === "object" || ($type === null && $hasProperties)) &&
            $hasProperties
        ) {
            $normalizedProperty["type"] ??= "object";

            return self::normalizeSchemaAtDepth($normalizedProperty, $depth);
        }

        if (
            ($type === "array" ||
                ($type === null &&
                    array_key_exists("items", $normalizedProperty))) &&
            isset($normalizedProperty["items"])
        ) {
            $normalizedProperty["type"] ??= "array";
            $normalizedProperty["items"] = self::normalizePropertyAtDepth(
                $propertyName . " item",
                $normalizedProperty["items"],
                $depth + 1,
            );
        }

        foreach (["anyOf", "oneOf", "allOf"] as $keyword) {
            if (
                !isset($normalizedProperty[$keyword]) ||
                !is_array($normalizedProperty[$keyword])
            ) {
                continue;
            }

            $subschemas = [];
            foreach ($normalizedProperty[$keyword] as $subschema) {
                $subschemas[] = is_array($subschema)
                    ? self::normalizePropertyAtDepth($propertyName, $subschema, $depth + 1)
                    : $subschema;
            }
            $normalizedProperty[$keyword] = $subschemas;
        }

        if (!self::hasCompositionKeyword($normalizedProperty)) {
            $normalizedProperty["type"] ??= "string";
        }
        $normalizedProperty["description"] ??= sprintf(
            "Property %s",
            $propertyName,
        );

        return $normalizedProperty;
    }

    /**
     * Normalize a tool specification and wrap direct JSON Schemas in Bedrock-compatible inputSchema.json form.
     *
     * @param ToolSpec|array<string, mixed> $toolSpec
     * @return array<string, mixed>
     */
    public static function normalizeToolSpec(ToolSpec|array $toolSpec): array
    {
        $normalized =
            $toolSpec instanceof ToolSpec ? $toolSpec->toArray() : $toolSpec;
        $inputSchema = $normalized["inputSchema"] ?? ["type" => "object"];
        if (!is_array($inputSchema)) {
            $inputSchema = ["type" => "object"];
        }

        /** @var array<string, mixed> $inputSchema */
        if (
            array_key_exists("json", $inputSchema) &&
            is_array($inputSchema["json"])
        ) {
            /** @var array<string, mixed> $jsonSchema */
            $jsonSchema = $inputSchema["json"];
            $inputSchema["json"] = self::normalizeSchema($jsonSchema);
            $normalized["inputSchema"] = $inputSchema;

            return $normalized;
        }

        $normalized["inputSchema"] = [
            "json" => self::normalizeSchema($inputSchema),
        ];

        return $normalized;
    }

    /**
     * Validate and normalize a tool specification.
     *
     * @param ToolSpec|array<string, mixed> $toolSpec
     * @return array<string, mixed>
     */
    public static function validateToolSpec(ToolSpec|array $toolSpec): array
    {
        $rawSpec =
            $toolSpec instanceof ToolSpec ? $toolSpec->toArray() : $toolSpec;
        foreach (["name", "description"] as $requiredField) {
            if (!array_key_exists($requiredField, $rawSpec)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        "Missing required field in tool spec: %s",
                        $requiredField,
                    ),
                );
            }
        }

        if (
            !is_string($rawSpec["name"]) ||
            !is_string($rawSpec["description"])
        ) {
            throw new \InvalidArgumentException(
                "Tool spec name and description must be strings.",
            );
        }
        ToolName::assertValid($rawSpec["name"]);

        $normalized = self::normalizeToolSpec($rawSpec);
        $inputSchema = $normalized["inputSchema"] ?? null;
        if (
            !is_array($inputSchema) ||
            !isset($inputSchema["json"]) ||
            !is_array($inputSchema["json"])
        ) {
            throw new \InvalidArgumentException(
                "Tool spec inputSchema must contain a JSON schema.",
            );
        }

        return $normalized;
    }

    /** @param list<mixed> $subschemas */
    private static function validateAnyOf(
        mixed $value,
        array $subschemas,
        string $path,
    ): ?string {
        foreach ($subschemas as $subschema) {
            if (!is_array($subschema)) {
                continue;
            }

            /** @var array<string, mixed> $subschema */
            if (self::validateValue($value, $subschema, $path) === null) {
                return null;
            }
        }

        return sprintf(
            "%s does not match any allowed schema.",
            self::label($path),
        );
    }

    /** @param array<string, mixed> $schema */
    private static function validateObject(
        mixed $value,
        array $schema,
        string $path,
    ): ?string {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return sprintf("%s must be of type object.", self::label($path));
        }

        foreach ($schema["required"] ?? [] as $required) {
            if (!is_string($required) || array_key_exists($required, $value)) {
                continue;
            }

            return self::missingRequiredMessage($path, $required);
        }

        $properties = $schema["properties"] ?? [];
        if (!is_array($properties)) {
            return null;
        }

        foreach ($properties as $name => $propertySchema) {
            if (
                !is_string($name) ||
                !array_key_exists($name, $value) ||
                !is_array($propertySchema)
            ) {
                continue;
            }

            /** @var array<string, mixed> $propertySchema */
            $error = self::validateValue(
                $value[$name],
                $propertySchema,
                self::childPath($path, $name),
            );
            if ($error !== null) {
                return $error;
            }
        }

        if (($schema["additionalProperties"] ?? null) === false) {
            foreach ($value as $name => $_) {
                if (is_string($name) && !array_key_exists($name, $properties)) {
                    return sprintf(
                        'Unexpected property "%s".',
                        self::qualifiedPropertyName($path, $name),
                    );
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $schema */
    private static function validateArray(
        mixed $value,
        array $schema,
        string $path,
    ): ?string {
        if (!is_array($value) || !array_is_list($value)) {
            return sprintf("%s must be of type array.", self::label($path));
        }

        if (!isset($schema["items"]) || !is_array($schema["items"])) {
            return null;
        }

        /** @var array<string, mixed> $itemsSchema */
        $itemsSchema = $schema["items"];
        foreach ($value as $index => $item) {
            $error = self::validateValue(
                $item,
                $itemsSchema,
                sprintf("%s[%d]", $path, $index),
            );
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $schema */
    private static function hasCompositionKeyword(array $schema): bool
    {
        foreach (self::COMPOSITION_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $schema)) {
                return true;
            }
        }

        return false;
    }

    private static function matchesType(mixed $value, string $type): bool
    {
        return match ($type) {
            "string" => is_string($value),
            "number" => is_int($value) || is_float($value),
            "integer" => is_int($value),
            "boolean" => is_bool($value),
            "array" => is_array($value) && array_is_list($value),
            "object" => is_array($value) &&
                ($value === [] || !array_is_list($value)),
            "null" => $value === null,
            default => true,
        };
    }

    private static function assertSchemaDepth(int $depth): void
    {
        if ($depth > self::MAX_SCHEMA_DEPTH) {
            throw new \InvalidArgumentException('Tool schema exceeds maximum normalization depth of 64.');
        }
    }

    private static function label(string $path): string
    {
        if (str_starts_with($path, "Property ")) {
            return $path;
        }

        return ucfirst($path);
    }

    private static function childPath(string $path, string $property): string
    {
        if (
            $path === "input" ||
            $path === "structured output" ||
            $path === "value"
        ) {
            return sprintf('Property "%s"', $property);
        }

        if (str_starts_with($path, 'Property "')) {
            return substr($path, 0, -1) . "." . $property . '"';
        }

        return $path . "." . $property;
    }

    private static function missingRequiredMessage(
        string $path,
        string $property,
    ): string {
        return sprintf(
            'Missing required property "%s".',
            self::qualifiedPropertyName($path, $property),
        );
    }

    private static function qualifiedPropertyName(
        string $path,
        string $property,
    ): string {
        if (str_starts_with($path, 'Property "')) {
            return trim(substr($path, strlen("Property ")), '"') .
                "." .
                $property;
        }

        return $property;
    }
}
