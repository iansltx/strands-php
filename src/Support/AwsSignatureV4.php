<?php

declare(strict_types=1);

namespace Strands\Support;

use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\RequestInterface;

/** Signs fully buffered PSR-7 requests. */
final readonly class AwsSignatureV4
{
    /** @var list<string> */
    private const array TRANSPORT_HEADERS = [
        'authorization', 'connection', 'content-length', 'expect', 'proxy-authorization', 'te', 'trailer',
        'transfer-encoding', 'upgrade', 'user-agent', 'x-amzn-trace-id',
    ];

    private string $region;
    private AwsCredentialProvider $credentials;

    public function __construct(
        private string $service,
        ?string $region = null,
        #[\SensitiveParameter] ?string $accessKeyId = null,
        #[\SensitiveParameter] ?string $secretAccessKey = null,
        #[\SensitiveParameter] ?string $sessionToken = null,
        ?AwsCredentialProvider $credentials = null,
    ) {
        $this->region = AwsCredentialProvider::region($region);
        $this->credentials = $credentials ?? new AwsCredentialProvider($accessKeyId, $secretAccessKey, $sessionToken, $this->region);
        if (preg_match('/\A[a-z0-9-]+\z/', $this->service) !== 1 || preg_match('/\A[a-z0-9-]+\z/', $this->region) !== 1) {
            throw new \InvalidArgumentException('AWS signing requires a service and region.');
        }
    }

    public function sign(RequestInterface $request, ?\DateTimeInterface $at = null): RequestInterface
    {
        $uri = $request->getUri();
        if ($uri->getHost() === '') {
            throw new \InvalidArgumentException('AWS signing requires an endpoint host.');
        }
        $credentials = $this->credentials->credentials();
        $sessionToken = $credentials->getSecurityToken();
        $host = $uri->getHost() . ($uri->getPort() === null ? '' : ':' . $uri->getPort());
        $path = $uri->getPath() === '' ? '/' : $uri->getPath();
        if ($this->service !== 's3') {
            $path = UriResolver::removeDotSegments($path);
        }
        $query = self::query($uri->getQuery());
        $payloadHash = hash('sha256', (string) $request->getBody());
        $timestamp = gmdate('Ymd\THis\Z', $at?->getTimestamp() ?? time());
        $date = substr($timestamp, 0, 8);
        $request = $request->withUri($uri->withPath($path)->withQuery($query))
            ->withHeader('Host', $host)
            ->withHeader('X-Amz-Date', $timestamp)
            ->withHeader('X-Amz-Content-Sha256', $payloadHash);
        if ($sessionToken !== null) {
            $request = $request->withHeader('X-Amz-Security-Token', $sessionToken);
        }
        $headers = array_diff_key(array_change_key_case($request->getHeaders()), array_fill_keys(self::TRANSPORT_HEADERS, true));
        ksort($headers, SORT_STRING);
        $canonicalHeaders = '';
        foreach ($headers as $header => $values) {
            $canonicalHeaders .= $header . ':' . implode(',', array_map(
                static fn (string $value): string => preg_replace('/[ \t]+/', ' ', trim($value)) ?? '',
                $values,
            )) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));
        $canonicalPath = $this->service === 's3' ? $path : str_replace('%2F', '/', rawurlencode($path));
        $canonical = implode("\n", [$request->getMethod(), $canonicalPath, $query, $canonicalHeaders, $signedHeaders, $payloadHash]);
        $scope = implode('/', [$date, $this->region, $this->service, 'aws4_request']);
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $timestamp, $scope, hash('sha256', $canonical)]);
        $key = 'AWS4' . $credentials->getSecretKey();
        foreach ([$date, $this->region, $this->service, 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }
        $signature = hash_hmac('sha256', $stringToSign, $key);

        return $request->withHeader('Authorization', 'AWS4-HMAC-SHA256 Credential=' . $credentials->getAccessKeyId() . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature);
    }

    private static function query(string $query): string
    {
        if ($query === '') {
            return '';
        }
        $parameters = [];
        foreach (explode('&', $query) as $entry) {
            [$key, $value] = array_pad(explode('=', $entry, 2), 2, '');
            $parameters[] = [rawurlencode(urldecode($key)), rawurlencode(urldecode($value))];
        }
        usort($parameters, static fn (array $left, array $right): int => strcmp($left[0], $right[0]) ?: strcmp($left[1], $right[1]));

        return implode('&', array_map(static fn (array $pair): string => $pair[0] . '=' . $pair[1], $parameters));
    }
}
