<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Strands\Storage\Storage;
use Strands\Support\Json;

final readonly class StorageOffloadedContentStore implements OffloadedContentStore
{
    public function __construct(private Storage $storage)
    {
    }

    /** @param list<array<string, mixed>> $content */
    public function put(
        string $status,
        array $content,
        string $contentType = OffloadedContent::DEFAULT_CONTENT_TYPE,
    ): string {
        $reference = bin2hex(random_bytes(16)) . '.json';
        $item = new OffloadedContent($reference, $status, $content, $contentType);
        $this->storage->write($reference, Json::encode($item));

        return $reference;
    }

    public function get(string $reference): ?OffloadedContent
    {
        $data = $this->storage->read($reference);
        if ($data === null) {
            return null;
        }
        $item = Json::decodeObject($data);
        $status = $item['status'] ?? null;
        $content = $item['content'] ?? null;
        $type = $item['contentType'] ?? OffloadedContent::DEFAULT_CONTENT_TYPE;
        if (!is_string($status) || !is_array($content) || !array_is_list($content) || !is_string($type)) {
            throw new \UnexpectedValueException('Invalid stored offloaded content.');
        }
        $blocks = [];
        foreach ($content as $block) {
            if (!is_array($block)) {
                throw new \UnexpectedValueException('Invalid stored offloaded content block.');
            }
            foreach (array_keys($block) as $key) {
                if (!is_string($key)) {
                    throw new \UnexpectedValueException('Stored content block keys must be strings.');
                }
            }
            $blocks[] = $block;
        }

        return new OffloadedContent($reference, $status, $blocks, $type);
    }

    public function remove(string $reference): void
    {
        $this->storage->delete($reference);
    }
}
