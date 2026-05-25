<?php

declare(strict_types=1);

namespace Strands\Models;

use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Strands\Support\Json;
use Strands\Tools\SchemaValidator;

final class StructuredOutputSchema
{
    /**
     * @param string|array<string, mixed>|null $schema
     */
    public static function from(
        string|array|null $schema,
        ?string $prompt = null,
    ): ?StructuredOutputRequest {
        if ($schema === null) {
            return null;
        }

        if (is_string($schema) && class_exists($schema)) {
            /** @var class-string $className */
            $className = $schema;

            return self::fromClass($className, $prompt);
        }

        if (is_string($schema)) {
            $schema = Json::decodeObject($schema);
        }

        if (
            isset($schema['json']) &&
            is_array($schema['json'])
        ) {
            /** @var array<string, mixed> $innerSchema */
            $innerSchema = $schema['json'];
            $schema = $innerSchema;
        }

        $normalized = self::normalize($schema);
        $name = self::sanitizeName(
            (string) ($normalized['title'] ?? $normalized['name'] ?? 'structured_output'),
        );

        return new StructuredOutputRequest(
            name: $name,
            schema: $normalized,
            prompt: $prompt ?? StructuredOutputRequest::DEFAULT_PROMPT,
        );
    }

    /** @param class-string $className */
    public static function fromClass(
        string $className,
        ?string $prompt = null,
    ): StructuredOutputRequest {
        $reflection = new ReflectionClass($className);
        $attribute = self::attribute($reflection);
        $name = self::sanitizeName(
            $attribute === null || $attribute->name === null
                ? $reflection->getShortName()
                : $attribute->name,
        );

        return new StructuredOutputRequest(
            name: $name,
            schema: self::schemaForClass($className),
            outputClass: $className,
            prompt: $prompt ?? StructuredOutputRequest::DEFAULT_PROMPT,
        );
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function normalize(array $schema): array
    {
        if (isset($schema['inputSchema']) && is_array($schema['inputSchema'])) {
            /** @var array<string, mixed> $inputSchema */
            $inputSchema = $schema['inputSchema'];
            $schema = $inputSchema;
        }

        if (isset($schema['json']) && is_array($schema['json'])) {
            /** @var array<string, mixed> $jsonSchema */
            $jsonSchema = $schema['json'];
            $schema = $jsonSchema;
        }

        return SchemaValidator::normalizeSchema($schema);
    }

    /**
     * @param class-string $className
     * @param array<class-string, true> $seen
     * @return array<string, mixed>
     */
    public static function schemaForClass(
        string $className,
        array $seen = [],
    ): array {
        if (isset($seen[$className])) {
            return [
                'type' => 'object',
                'additionalProperties' => true,
            ];
        }
        $seen[$className] = true;

        $reflection = new ReflectionClass($className);
        $attribute = self::attribute($reflection);
        $description = $attribute === null || $attribute->description === null
            ? self::docCommentSummary($reflection)
            : $attribute->description;
        $schema = [
            'type' => 'object',
            'title' => self::sanitizeName(
                $attribute === null || $attribute->name === null
                ? $reflection->getShortName()
                : $attribute->name,
            ),
            'properties' => [],
            'additionalProperties' => false,
        ];
        if ($description !== null) {
            $schema['description'] = $description;
        }

        $required = [];
        $constructor = $reflection->getConstructor();
        if ($constructor !== null && $constructor->getParameters() !== []) {
            foreach ($constructor->getParameters() as $parameter) {
                $fieldAttribute = self::attribute($parameter);
                $fieldName = $fieldAttribute === null || $fieldAttribute->name === null
                    ? $parameter->getName()
                    : $fieldAttribute->name;
                $schema['properties'][$fieldName] = self::propertySchema(
                    $fieldName,
                    $parameter->getType(),
                    $fieldAttribute,
                    $seen,
                );

                if (self::isRequiredParameter($parameter, $fieldAttribute)) {
                    $required[] = $fieldName;
                }
            }
        } else {
            foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->isStatic()) {
                    continue;
                }

                $fieldAttribute = self::attribute($property);
                $fieldName = $fieldAttribute === null || $fieldAttribute->name === null
                    ? $property->getName()
                    : $fieldAttribute->name;
                $schema['properties'][$fieldName] = self::propertySchema(
                    $fieldName,
                    $property->getType(),
                    $fieldAttribute,
                    $seen,
                );

                if (self::isRequiredProperty($property, $fieldAttribute)) {
                    $required[] = $fieldName;
                }
            }
        }

        if ($required !== []) {
            $schema['required'] = $required;
        }

        /** @var array<string, mixed> $normalized */
        $normalized = self::normalize($schema);

        return $normalized;
    }

    /**
     * @param class-string $className
     * @param array<string, mixed> $data
     */
    public static function hydrate(string $className, array $data): object
    {
        $reflection = new ReflectionClass($className);

        if ($reflection->hasMethod('fromArray')) {
            $method = $reflection->getMethod('fromArray');
            if ($method->isPublic() && $method->isStatic()) {
                $result = $method->invoke(null, $data);
                if (!$result instanceof $className) {
                    throw new \InvalidArgumentException(
                        sprintf(
                            '%s::fromArray() must return an instance of %s.',
                            $className,
                            $className,
                        ),
                    );
                }

                return $result;
            }
        }

        $constructor = $reflection->getConstructor();
        if ($constructor !== null) {
            $arguments = [];
            foreach ($constructor->getParameters() as $parameter) {
                $fieldName = self::fieldName($parameter);
                if (array_key_exists($fieldName, $data)) {
                    $arguments[] = self::hydrateValueForType(
                        $data[$fieldName],
                        $parameter->getType(),
                    );
                    continue;
                }

                if ($parameter->isDefaultValueAvailable()) {
                    $arguments[] = $parameter->getDefaultValue();
                    continue;
                }

                if ($parameter->allowsNull()) {
                    $arguments[] = null;
                    continue;
                }

                throw new \InvalidArgumentException(
                    sprintf('Missing required structured output field "%s".', $fieldName),
                );
            }

            return $reflection->newInstanceArgs($arguments);
        }

        $object = $reflection->newInstanceWithoutConstructor();
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $fieldName = self::fieldName($property);
            if (!array_key_exists($fieldName, $data)) {
                continue;
            }

            $property->setValue(
                $object,
                self::hydrateValueForType($data[$fieldName], $property->getType()),
            );
        }

        return $object;
    }

    /**
     * @param array<class-string, true> $seen
     * @return array<string, mixed>
     */
    private static function propertySchema(
        string $fieldName,
        ?ReflectionType $type,
        ?JsonSchema $attribute,
        array $seen,
    ): array {
        $schema = self::schemaForType($type, $seen);
        $schema['description'] ??= $attribute === null || $attribute->description === null
            ? sprintf('Property %s', $fieldName)
            : $attribute->description;

        if ($attribute !== null) {
            $schema = self::applyAttribute($schema, $attribute);
        }

        return $schema;
    }

    /**
     * @param array<class-string, true> $seen
     * @return array<string, mixed>
     */
    private static function schemaForType(
        ?ReflectionType $type,
        array $seen,
    ): array {
        if ($type === null) {
            return ['type' => 'string'];
        }

        if ($type instanceof ReflectionNamedType) {
            return self::schemaForNamedType($type, $seen);
        }

        if ($type instanceof ReflectionUnionType) {
            return self::schemaForUnionType($type, $seen);
        }

        if ($type instanceof ReflectionIntersectionType) {
            return ['type' => 'object'];
        }

        return ['type' => 'string'];
    }

    /**
     * @param array<class-string, true> $seen
     * @return array<string, mixed>
     */
    private static function schemaForNamedType(
        ReflectionNamedType $type,
        array $seen,
    ): array {
        $name = $type->getName();
        $schema = match ($name) {
            'string' => ['type' => 'string'],
            'int' => ['type' => 'integer'],
            'float' => ['type' => 'number'],
            'bool' => ['type' => 'boolean'],
            'array' => ['type' => 'array'],
            'object' => ['type' => 'object'],
            'mixed' => [],
            'null' => ['type' => 'null'],
            default => self::schemaForClassLikeType($name, $seen),
        };

        if ($type->allowsNull() && ($schema['type'] ?? null) !== 'null') {
            $schema = self::addNullType($schema);
        }

        return $schema;
    }

    /**
     * @param array<class-string, true> $seen
     * @return array<string, mixed>
     */
    private static function schemaForUnionType(
        ReflectionUnionType $type,
        array $seen,
    ): array {
        $simpleTypes = [];
        $schemas = [];
        foreach ($type->getTypes() as $unionType) {
            if (!$unionType instanceof ReflectionNamedType) {
                $schemas[] = ['type' => 'object'];
                continue;
            }
            $schema = self::schemaForNamedType($unionType, $seen);
            if (
                count($schema) === 1 &&
                array_key_exists('type', $schema) &&
                (is_string($schema['type']) || is_array($schema['type']))
            ) {
                foreach ((array) $schema['type'] as $schemaType) {
                    if (is_string($schemaType)) {
                        $simpleTypes[] = $schemaType;
                    }
                }
                continue;
            }

            $schemas[] = $schema;
        }

        if ($schemas === []) {
            return ['type' => array_values(array_unique($simpleTypes))];
        }

        foreach ($simpleTypes as $simpleType) {
            $schemas[] = ['type' => $simpleType];
        }

        return ['anyOf' => $schemas];
    }

    /**
     * @param array<class-string, true> $seen
     * @return array<string, mixed>
     */
    private static function schemaForClassLikeType(
        string $name,
        array $seen,
    ): array {
        if (enum_exists($name) && is_subclass_of($name, \BackedEnum::class)) {
            /** @var class-string<\BackedEnum> $enumClass */
            $enumClass = $name;
            $values = array_map(
                static fn(\BackedEnum $case): string|int => $case->value,
                $enumClass::cases(),
            );
            $valueType = is_int($values[0] ?? null) ? 'integer' : 'string';

            return ['type' => $valueType, 'enum' => $values];
        }

        if (is_a($name, \DateTimeInterface::class, true)) {
            return ['type' => 'string', 'format' => 'date-time'];
        }

        if (class_exists($name)) {
            /** @var class-string $className */
            $className = $name;

            return self::schemaForClass($className, $seen);
        }

        return ['type' => 'object'];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function applyAttribute(
        array $schema,
        JsonSchema $attribute,
    ): array {
        if ($attribute->description !== null) {
            $schema['description'] = $attribute->description;
        }
        if ($attribute->type !== null) {
            $schema['type'] = $attribute->type;
        }
        if ($attribute->format !== null) {
            $schema['format'] = $attribute->format;
        }
        if ($attribute->values !== null) {
            $schema['enum'] = $attribute->values;
        }
        if ($attribute->items !== null) {
            $schema['items'] = $attribute->items;
        }
        if ($attribute->nullable === true) {
            $schema = self::addNullType($schema);
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function addNullType(array $schema): array
    {
        $type = $schema['type'] ?? null;
        if ($type === null) {
            $schema['type'] = ['object', 'null'];

            return $schema;
        }

        if (is_array($type)) {
            if (!in_array('null', $type, true)) {
                $type[] = 'null';
            }
            $schema['type'] = array_values($type);

            return $schema;
        }

        if ($type !== 'null') {
            $schema['type'] = [$type, 'null'];
        }

        return $schema;
    }

    private static function isRequiredParameter(
        ReflectionParameter $parameter,
        ?JsonSchema $attribute,
    ): bool {
        if ($attribute?->required !== null) {
            return $attribute->required;
        }

        return !$parameter->isDefaultValueAvailable() && !$parameter->allowsNull();
    }

    private static function isRequiredProperty(
        ReflectionProperty $property,
        ?JsonSchema $attribute,
    ): bool {
        if ($attribute?->required !== null) {
            return $attribute->required;
        }

        if ($property->hasDefaultValue()) {
            return false;
        }

        $type = $property->getType();

        return !$type instanceof ReflectionType || !$type->allowsNull();
    }

    private static function fieldName(
        ReflectionParameter|ReflectionProperty $reflection,
    ): string {
        $attribute = self::attribute($reflection);

        return $attribute === null || $attribute->name === null
            ? $reflection->getName()
            : $attribute->name;
    }

    /** @param ReflectionClass<object>|ReflectionParameter|ReflectionProperty $reflection */
    private static function attribute(
        ReflectionClass|ReflectionParameter|ReflectionProperty $reflection,
    ): ?JsonSchema {
        $attributes = $reflection->getAttributes(JsonSchema::class);
        if ($attributes === []) {
            return null;
        }

        return $attributes[0]->newInstance();
    }

    /** @param ReflectionClass<object> $reflection */
    private static function docCommentSummary(ReflectionClass $reflection): ?string
    {
        $comment = $reflection->getDocComment();
        if ($comment === false) {
            return null;
        }

        $lines = preg_split('/\R/', $comment) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            $line = trim($line, "/\t *");
            if ($line === '' || str_starts_with($line, '@')) {
                continue;
            }

            return $line;
        }

        return null;
    }

    private static function sanitizeName(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $name) ?: 'structured_output';
        $name = trim($name, '_-');
        if ($name === '') {
            $name = 'structured_output';
        }

        return substr($name, 0, 64);
    }

    private static function hydrateValueForType(
        mixed $value,
        ?ReflectionType $type,
    ): mixed {
        if ($value === null || $type === null) {
            return $value;
        }

        if ($type instanceof ReflectionNamedType) {
            return self::hydrateValueForNamedType($value, $type);
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $unionType) {
                if (!$unionType instanceof ReflectionNamedType) {
                    continue;
                }
                if ($unionType->getName() === 'null') {
                    continue;
                }

                try {
                    return self::hydrateValueForNamedType($value, $unionType);
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        return $value;
    }

    private static function hydrateValueForNamedType(
        mixed $value,
        ReflectionNamedType $type,
    ): mixed {
        if ($type->isBuiltin()) {
            return $value;
        }

        $name = $type->getName();
        if (enum_exists($name) && is_subclass_of($name, \BackedEnum::class)) {
            /** @var class-string<\BackedEnum> $enumClass */
            $enumClass = $name;

            return $enumClass::from($value);
        }

        if (class_exists($name) && is_array($value)) {
            /** @var class-string $className */
            $className = $name;
            /** @var array<string, mixed> $value */
            return self::hydrate($className, $value);
        }

        return $value;
    }
}
