<?php

declare(strict_types=1);

namespace Strands\VendedMemoryStores;

use Strands\Memory\AwsHttpClient;

final readonly class BedrockKnowledgeBaseConfig
{
    public function __construct(
        public string $knowledgeBaseId,
        public AwsHttpClient $client = new AwsHttpClient(),
        public ?string $knowledgeBaseType = null,
        public string $dataSourceType = 'OTHER',
        public ?string $dataSourceId = null,
        public string $scopeMetadataKey = 'namespace',
        public ?string $s3Bucket = null,
        public string $s3Prefix = 'memories/',
        public ?string $agentEndpoint = null,
        public ?string $runtimeEndpoint = null,
    ) {
        if (
            $knowledgeBaseId === '' || $scopeMetadataKey === '' ||
            !in_array($dataSourceType, ['CUSTOM', 'S3', 'OTHER'], true)
        ) {
            throw new \InvalidArgumentException('Invalid knowledge base configuration.');
        }
    }
}
