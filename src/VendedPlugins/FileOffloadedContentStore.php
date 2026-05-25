<?php

declare(strict_types=1);

namespace Strands\VendedPlugins;

use Closure;
use Strands\Support\Json;

final class FileOffloadedContentStore implements OffloadedContentStore
{
    private const METADATA_FILE = ".metadata.json";

    /** @var Closure(): string */
    private Closure $referenceGenerator;

    public function __construct(
        private readonly string $directory,
        ?callable $referenceGenerator = null,
    ) {
        $this->referenceGenerator = Closure::fromCallable(
            $referenceGenerator ?? static fn(): string => bin2hex(random_bytes(8)),
        );
    }

    /** @param list<array<string, mixed>> $content */
    public function put(
        string $status,
        array $content,
        string $contentType = OffloadedContent::DEFAULT_CONTENT_TYPE,
    ): string {
        $this->ensureDirectory();
        $reference = $this->nextReference();
        $offloaded = new OffloadedContent(
            reference: $reference,
            status: $status,
            content: $content,
            contentType: $contentType,
        );

        $written = file_put_contents(
            $this->contentPath($reference),
            Json::encode($offloaded->jsonSerialize()),
        );
        if ($written === false) {
            throw new \RuntimeException(
                sprintf('Unable to write offloaded content "%s".', $reference),
            );
        }

        $metadata = $this->loadMetadata();
        $metadata[$reference] = [
            "contentType" => $contentType,
            "status" => $status,
            "file" => $this->contentFileName($reference),
        ];
        $this->saveMetadata($metadata);

        return $reference;
    }

    public function get(string $reference): ?OffloadedContent
    {
        $metadata = $this->loadMetadata();
        $path = $this->contentPath($reference);
        if (!is_file($path)) {
            return null;
        }

        $payload = file_get_contents($path);
        if ($payload === false) {
            throw new \RuntimeException(
                sprintf('Unable to read offloaded content "%s".', $reference),
            );
        }

        return $this->offloadedFromPayload(
            Json::decodeObject($payload),
            $reference,
            $metadata[$reference] ?? [],
        );
    }

    public function remove(string $reference): void
    {
        $path = $this->contentPath($reference);
        if (is_file($path)) {
            unlink($path);
        }

        $metadata = $this->loadMetadata();
        unset($metadata[$reference]);
        $this->saveMetadata($metadata);
    }

    private function nextReference(): string
    {
        $base = $this->sanitizeReference(($this->referenceGenerator)());
        $reference = $base;
        $suffix = 1;
        while (is_file($this->contentPath($reference))) {
            $reference = sprintf("%s-%d", $base, $suffix);
            $suffix++;
        }

        return $reference;
    }

    private function sanitizeReference(string $reference): string
    {
        $sanitized = str_replace(["..", "/", "\\"], "_", $reference);
        $sanitized = preg_replace('/[^A-Za-z0-9_.-]+/', "_", $sanitized) ?? "";
        $sanitized = trim($sanitized, "_");

        return $sanitized === "" ? bin2hex(random_bytes(8)) : $sanitized;
    }

    private function contentFileName(string $reference): string
    {
        return $this->sanitizeReference($reference) . ".json";
    }

    private function contentPath(string $reference): string
    {
        return $this->directoryPath() . DIRECTORY_SEPARATOR . $this->contentFileName($reference);
    }

    private function metadataPath(): string
    {
        return $this->directoryPath() . DIRECTORY_SEPARATOR . self::METADATA_FILE;
    }

    private function directoryPath(): string
    {
        return rtrim($this->directory, DIRECTORY_SEPARATOR);
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directoryPath())) {
            return;
        }

        if (!mkdir($this->directoryPath(), recursive: true) && !is_dir($this->directoryPath())) {
            throw new \RuntimeException(
                sprintf('Unable to create offloaded content directory "%s".', $this->directoryPath()),
            );
        }
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function loadMetadata(): array
    {
        $path = $this->metadataPath();
        if (!is_file($path)) {
            return [];
        }

        $contents = file_get_contents($path);
        if ($contents === false || $contents === "") {
            return [];
        }

        $decoded = Json::decodeObject($contents);
        $metadata = [];
        foreach ($decoded as $reference => $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $normalized = [];
            foreach ($entry as $key => $value) {
                if (is_string($value)) {
                    $normalized[(string) $key] = $value;
                }
            }

            $metadata[(string) $reference] = $normalized;
        }

        return $metadata;
    }

    /** @param array<string, array<string, string>> $metadata */
    private function saveMetadata(array $metadata): void
    {
        $this->ensureDirectory();
        $written = file_put_contents(
            $this->metadataPath(),
            Json::encode($metadata),
        );
        if ($written === false) {
            throw new \RuntimeException(
                sprintf('Unable to write offloaded content metadata "%s".', $this->metadataPath()),
            );
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $metadata
     */
    private function offloadedFromPayload(
        array $payload,
        string $fallbackReference,
        array $metadata,
    ): OffloadedContent {
        $content = [];
        if (isset($payload["content"]) && is_array($payload["content"])) {
            foreach ($payload["content"] as $block) {
                if (!is_array($block)) {
                    continue;
                }

                /** @var array<string, mixed> $block */
                $content[] = $block;
            }
        }

        $contentType = $payload["contentType"] ?? ($payload["content_type"] ?? null);

        return new OffloadedContent(
            reference: is_string($payload["reference"] ?? null)
                ? $payload["reference"]
                : $fallbackReference,
            status: is_string($payload["status"] ?? null)
                ? $payload["status"]
                : ($metadata["status"] ?? "success"),
            content: $content,
            contentType: is_string($contentType)
                ? $contentType
                : ($metadata["contentType"] ?? OffloadedContent::DEFAULT_CONTENT_TYPE),
        );
    }
}
