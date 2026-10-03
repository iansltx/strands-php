<?php

declare(strict_types=1);

namespace Strands\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Strands\Mcp\McpTool;
use Strands\Mcp\McpToolAdapter;
use Strands\Mcp\TransportMcpClient;
use Strands\Tests\Fixtures\RecordingMcpTransport;
use Strands\Tools\ToolSpec;

final class UpstreamToolingMetadataTest extends TestCase
{
    public function testRemoteOutputSchemaAndAnnotationsSurviveAdaptation(): void
    {
        $payload = [
            'name' => 'lookup',
            'inputSchema' => ['type' => 'object'],
            'outputSchema' => ['type' => 'object', 'required' => ['value']],
            'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false],
        ];
        $remote = McpTool::fromArray($payload);
        $adapter = McpToolAdapter::fromRemoteTool(
            new TransportMcpClient(new RecordingMcpTransport([])),
            $remote,
        );

        self::assertSame($payload['outputSchema'], $remote->toArray()['outputSchema']);
        self::assertSame($payload['annotations'], $remote->toArray()['annotations']);
        self::assertSame($remote->outputSchema, $adapter->spec()->outputSchema);
        self::assertSame($remote->annotations, $adapter->spec()->annotations);
        self::assertSame($remote->annotations, $adapter->spec()->normalized()['annotations']);
        self::assertSame($remote->outputSchema, $adapter->spec()->normalized()['outputSchema']);
    }

    public function testAbsentAndEmptyAnnotationsDoNotChangeExistingSpecShape(): void
    {
        $spec = new ToolSpec('lookup', 'Look up a value.', annotations: []);

        self::assertSame([
            'name' => 'lookup',
            'description' => 'Look up a value.',
            'inputSchema' => ['type' => 'object'],
        ], $spec->toArray());
        self::assertArrayNotHasKey('annotations', McpTool::fromArray([
            'name' => 'lookup',
            'annotations' => [],
            'outputSchema' => 'invalid',
        ])->toArray());
    }
}
