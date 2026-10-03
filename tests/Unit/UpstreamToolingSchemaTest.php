<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Tools\SchemaValidator;

final class UpstreamToolingSchemaTest extends TestCase
{
    public function testNormalizationPreservesCallerSchemaAndNullableEnums(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'status' => ['anyOf' => [['type' => 'string', 'enum' => ['ready']], ['type' => 'null']]],
        ]];
        $original = $schema;
        $normalized = SchemaValidator::normalizeSchema($schema);

        self::assertSame($original, $schema);
        self::assertArrayNotHasKey('type', $normalized['properties']['status']);
        self::assertNull(SchemaValidator::validate(['status' => null], $normalized));
        self::assertNull(SchemaValidator::validate(['status' => 'ready'], $normalized));
        self::assertNotNull(SchemaValidator::validate(['status' => 'invalid'], $normalized));
    }

    public function testOverlyNestedArraySchemaFailsWithControlledError(): void
    {
        $schema = ['type' => 'string'];
        for ($depth = 0; $depth < 65; $depth++) {
            $schema = ['type' => 'array', 'items' => $schema];
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('maximum normalization depth');
        SchemaValidator::normalizeSchema($schema);
    }

    public function testSchemaAtDepthLimitStillNormalizes(): void
    {
        $schema = ['type' => 'string'];
        for ($depth = 0; $depth < 64; $depth++) {
            $schema = ['type' => 'array', 'items' => $schema];
        }

        self::assertSame('array', SchemaValidator::normalizeSchema($schema)['type']);
    }
}
