<?php

declare(strict_types=1);

namespace Strands\Models;

use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\UriInterface;
use Strands\Exceptions\ConfigurationException;

/** @internal */
final class ProviderBaseUri
{
    public static function fromEnvironment(string $name): ?UriInterface
    {
        $url = trim(getenv($name) ?: '');
        if ($url === '') {
            return null;
        }

        $uri = new Uri($url);
        if (!in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === '') {
            throw new ConfigurationException($name . ' must be an absolute HTTP URL.');
        }

        return $uri->withFragment('');
    }

    public static function appendPath(UriInterface $baseUri, string $path): string
    {
        return (string) $baseUri->withPath(rtrim($baseUri->getPath(), '/') . '/' . ltrim($path, '/'));
    }
}
