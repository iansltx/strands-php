<?php

declare(strict_types=1);

namespace Strands\Support;

use Aws\Endpoint\EndpointProvider;
use Aws\Endpoint\PartitionEndpointProvider;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\UriInterface;
use Strands\Exceptions\ConfigurationException;

/** @internal Resolves regional endpoints using the AWS SDK partition definitions. */
final class AwsServiceEndpoint
{
    private static ?PartitionEndpointProvider $provider = null;

    public static function forRegion(string $service, string $region): string
    {
        $provider = self::$provider ??= PartitionEndpointProvider::defaultProvider(['s3_us_east_1_regional_endpoint' => 'regional']);
        $endpoint = EndpointProvider::resolve($provider, ['service' => $service, 'region' => $region]);
        if (!is_string($endpoint['endpoint'] ?? null)) {
            throw new ConfigurationException(sprintf('Unable to resolve an endpoint for %s in %s.', $service, $region));
        }

        return $endpoint['endpoint'];
    }

    public static function signingHost(string $endpoint, ?ClientInterface $client = null): string
    {
        $base = $client?->getConfig('base_uri');
        $uri = $base instanceof UriInterface ? $base : new Uri(is_string($base) ? $base : $endpoint);
        if ($uri->getHost() === '') {
            $uri = new Uri($endpoint);
        }

        return $uri->getHost() . ($uri->getPort() === null ? '' : ':' . $uri->getPort());
    }
}
