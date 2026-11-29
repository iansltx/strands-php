<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Tools\SchemaValidator;
use Strands\Tools\ToolSpec;

final class SchemaValidatorTest extends TestCase
{
    public function testCircularReferencesFailWhileRecursiveValuesCanTerminate(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['child' => ['anyOf' => [['$ref' => '#'], ['const' => null]]]],
        ];
        self::assertNull(SchemaValidator::validateValue(['child' => ['child' => null]], $schema));
        self::assertNotNull(SchemaValidator::validateValue(['child' => false], $schema));
        self::assertStringContainsString('circular schema reference', SchemaValidator::validateValue([], ['$ref' => '#']) ?? '');
    }

    public function testNativeFallbackConstraintsValidateListsMapsAndStrings(): void
    {
        $tuple = ['type' => 'array', 'prefixItems' => [['const' => 'pair'], ['type' => 'integer']], 'items' => false, 'minItems' => 2];
        self::assertNull(SchemaValidator::validateValue(['pair', 3], $tuple));
        self::assertNotNull(SchemaValidator::validateValue(['pair'], $tuple));
        self::assertNotNull(SchemaValidator::validateValue(['pair', 3, 4], $tuple));
        $map = ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'minLength' => 2, 'pattern' => '^A']];
        self::assertNull(SchemaValidator::validateValue(['key' => 'Aü'], $map));
        self::assertNotNull(SchemaValidator::validateValue(['key' => 'A'], $map));
        self::assertNotNull(SchemaValidator::validateValue(['key' => 'bb'], $map));
        self::assertNotNull(SchemaValidator::validateValue(1, ['oneOf' => [['type' => 'integer'], ['type' => 'number']]]));
    }

    public function testValidateSkipsScalarSchemasWithoutCompositionKeywords(): void
    {
        self::assertNull(
            SchemaValidator::validate(
                ["value" => "anything"],
                ["type" => "string"],
            ),
        );
    }

    public function testObjectValidationCoversRequiredNestedAndAdditionalProperties(): void
    {
        $schema = [
            "type" => "object",
            "required" => ["name", "nested"],
            "additionalProperties" => false,
            "properties" => [
                "name" => ["type" => "string"],
                "nested" => [
                    "type" => "object",
                    "required" => ["count"],
                    "properties" => [
                        "count" => ["type" => "integer"],
                    ],
                ],
            ],
        ];

        self::assertSame(
            'Missing required property "name".',
            SchemaValidator::validate([], $schema),
        );
        self::assertSame(
            'Property "nested.count" must be of type integer.',
            SchemaValidator::validate(
                ["name" => "valid", "nested" => ["count" => "bad"]],
                $schema,
            ),
        );
        self::assertSame(
            'Unexpected property "extra".',
            SchemaValidator::validate(
                [
                    "name" => "valid",
                    "nested" => ["count" => 1],
                    "extra" => true,
                ],
                $schema,
            ),
        );
        self::assertNull(
            SchemaValidator::validate(
                ["name" => "valid", "nested" => ["count" => 1]],
                $schema,
            ),
        );
    }

    public function testArrayValidationCoversListShapeAndIndexedItemPaths(): void
    {
        $schema = [
            "type" => "array",
            "items" => [
                "type" => "object",
                "required" => ["id"],
                "properties" => [
                    "id" => ["type" => "integer"],
                ],
            ],
        ];

        self::assertSame(
            "Value must be of type array.",
            SchemaValidator::validateValue(["not" => "a list"], $schema),
        );
        self::assertSame(
            "Value[1].id must be of type integer.",
            SchemaValidator::validateValue(
                [["id" => 1], ["id" => "bad"]],
                $schema,
            ),
        );
        self::assertNull(
            SchemaValidator::validateValue([["id" => 1], ["id" => 2]], $schema),
        );
    }

    public function testScalarEnumAndUnionValidation(): void
    {
        self::assertNull(
            SchemaValidator::validateValue(1.5, ["type" => "number"]),
        );
        self::assertNull(
            SchemaValidator::validateValue(null, [
                "type" => ["null", "string"],
            ]),
        );
        self::assertNull(
            SchemaValidator::validateValue("ok", [
                "type" => ["null", "string"],
            ]),
        );
        self::assertNull(
            SchemaValidator::validateValue("anything", ["type" => "custom"]),
        );

        self::assertSame(
            "Value must be of type integer.",
            SchemaValidator::validateValue(1.5, ["type" => "integer"]),
        );
        self::assertSame(
            'Value must be one of ["red","blue"].',
            SchemaValidator::validateValue("green", [
                "enum" => ["red", "blue"],
            ]),
        );
        self::assertSame(
            "Value must be of type string.",
            SchemaValidator::validateValue(2, ["type" => ["null", "string"]]),
        );
    }

    public function testCompositionKeywordsValidateAnyOneAllAndNot(): void
    {
        self::assertNull(
            SchemaValidator::validateValue("ok", [
                "anyOf" => [["type" => "string"], ["type" => "integer"]],
            ]),
        );
        self::assertNull(
            SchemaValidator::validateValue(10, [
                "oneOf" => [["type" => "string"], ["type" => "integer"]],
            ]),
        );
        self::assertSame(
            "Value does not match any allowed schema.",
            SchemaValidator::validateValue(false, [
                "anyOf" => [["type" => "string"], ["type" => "integer"]],
            ]),
        );
        self::assertSame(
            'Property "name" must be of type string.',
            SchemaValidator::validateValue(
                ["name" => 123],
                [
                    "allOf" => [
                        ["type" => "object", "required" => ["name"]],
                        [
                            "type" => "object",
                            "properties" => ["name" => ["type" => "string"]],
                        ],
                    ],
                ],
            ),
        );
        self::assertSame(
            "Value must not match the disallowed schema.",
            SchemaValidator::validateValue("blocked", [
                "not" => ["type" => "string"],
            ]),
        );
        self::assertNull(
            SchemaValidator::validateValue(42, ["not" => ["type" => "string"]]),
        );
        self::assertSame(
            "Input does not match any allowed schema.",
            SchemaValidator::validate(
                [],
                ["anyOf" => [["type" => "object", "required" => ["name"]]]],
            ),
        );
    }

    public function testNormalizeSchemaHandlesObjectsArraysAndCompositions(): void
    {
        $schema = SchemaValidator::normalizeSchema([
            "type" => "object",
            "properties" => [
                "plain" => [],
                "fallback" => "not-a-schema",
                "items" => ["type" => "array", "items" => []],
                "nested" => [
                    "type" => "object",
                    "properties" => ["child" => []],
                ],
                "reference" => ['$ref' => "#/defs/Reference"],
                "choice" => ["oneOf" => [["type" => "string"]]],
            ],
        ]);

        self::assertSame("object", $schema["type"]);
        self::assertSame([], $schema["required"]);
        self::assertSame("string", $schema["properties"]["plain"]["type"]);
        self::assertSame(
            "Property plain",
            $schema["properties"]["plain"]["description"],
        );
        self::assertSame("string", $schema["properties"]["fallback"]["type"]);
        self::assertSame(
            "string",
            $schema["properties"]["items"]["items"]["type"],
        );
        self::assertSame([], $schema["properties"]["nested"]["required"]);
        self::assertSame(
            "string",
            $schema["properties"]["nested"]["properties"]["child"]["type"],
        );
        self::assertSame(
            ['$ref' => "#/defs/Reference"],
            $schema["properties"]["reference"],
        );
        self::assertArrayNotHasKey("type", $schema["properties"]["choice"]);
        self::assertSame(
            "Property choice",
            $schema["properties"]["choice"]["description"],
        );

        $arraySchema = SchemaValidator::normalizeSchema([
            "type" => "array",
            "items" => [
                "type" => "object",
                "properties" => ["id" => []],
            ],
        ]);
        self::assertSame("object", $arraySchema["items"]["type"]);
        self::assertSame([], $arraySchema["items"]["required"]);

        $composed = SchemaValidator::normalizeSchema([
            "anyOf" => [["properties" => ["name" => []]], "not-a-schema"],
        ]);
        self::assertSame("object", $composed["anyOf"][0]["type"]);
        self::assertSame("not-a-schema", $composed["anyOf"][1]);
    }

    public function testToolSpecNormalizationAndValidation(): void
    {
        $alreadyWrapped = SchemaValidator::normalizeToolSpec([
            "name" => "lookup",
            "description" => "Lookup records.",
            "inputSchema" => [
                "json" => [
                    "properties" => ["query" => []],
                ],
            ],
        ]);
        self::assertSame(
            "string",
            $alreadyWrapped["inputSchema"]["json"]["properties"]["query"][
                "type"
            ],
        );

        $nonArraySchema = SchemaValidator::normalizeToolSpec([
            "name" => "lookup",
            "description" => "Lookup records.",
            "inputSchema" => "not-a-schema",
        ]);
        self::assertSame(
            "object",
            $nonArraySchema["inputSchema"]["json"]["type"],
        );

        $toolSpec = new ToolSpec("lookup_again", "Lookup again.", [
            "properties" => ["query" => []],
        ]);
        self::assertSame(
            "lookup_again",
            SchemaValidator::validateToolSpec($toolSpec)["name"],
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "Missing required field in tool spec: description",
        );
        SchemaValidator::validateToolSpec(["name" => "lookup"]);
    }

    public function testToolSpecValidationRequiresStringNameAndDescription(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "Tool spec name and description must be strings.",
        );

        SchemaValidator::validateToolSpec([
            "name" => "lookup",
            "description" => 123,
        ]);
    }
}
