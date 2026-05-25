<?php

declare(strict_types=1);

namespace Strands\Messages;

use Strands\Support\Json;

final readonly class S3Location implements \JsonSerializable
{
    public function __construct(public string $uri, public ?string $bucketOwner = null)
    {
        if (!str_starts_with($uri, 's3://')) {
            throw new \InvalidArgumentException('S3 location URI must start with s3://.');
        }
    }

    /** @return array{type: string, uri: string, bucketOwner?: string} */
    public function toArray(): array
    {
        /** @var array{type: string, uri: string, bucketOwner?: string} $data */
        $data = Json::omitNull([
            'type' => 's3',
            'uri' => $this->uri,
            'bucketOwner' => $this->bucketOwner,
        ]);

        return $data;
    }

    /** @return array{type: string, uri: string, bucketOwner?: string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** @param array{uri: string, bucketOwner?: string} $data */
    public static function fromArray(array $data): self
    {
        return new self($data['uri'], $data['bucketOwner'] ?? null);
    }
}
