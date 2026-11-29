<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Psr\Http\Message\RequestInterface;
use Strands\Models\AwsEventStreamEncoder;
use Strands\Support\Json;

/** @internal SigV4 request and frame signing for Bedrock's duplex operation. */
final class NovaSonicSigner
{
    public const string MEDIA_TYPE = 'application/vnd.amazon.eventstream';
    private const string SERVICE = 'bedrock';

    private ?string $previousSignature = null;

    public function __construct(
        private readonly string $region,
        private readonly string $accessKeyId,
        #[\SensitiveParameter] private readonly string $secretAccessKey,
        #[\SensitiveParameter] private readonly ?string $sessionToken,
    ) {
    }

    public function signRequest(RequestInterface $request, \DateTimeImmutable $time): RequestInterface
    {
        $uri = $request->getUri();
        if ($uri->getScheme() !== 'https' || $uri->getHost() === '' || $uri->getQuery() !== '' || $uri->getUserInfo() !== '') {
            throw new \InvalidArgumentException('Nova Sonic requires an HTTPS endpoint without a query or user information.');
        }
        [$dateTime, $scope, $key] = $this->parameters($time);
        $host = $uri->getHost() . ($uri->getPort() === null ? '' : ':' . $uri->getPort());
        $headers = ['content-type' => self::MEDIA_TYPE, 'host' => $host, 'x-amz-date' => $dateTime];
        if ($this->sessionToken !== null && $this->sessionToken !== '') {
            $headers['x-amz-security-token'] = $this->sessionToken;
        }
        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));
        $canonicalPath = implode('/', array_map(rawurlencode(...), explode('/', $uri->getPath())));
        $canonical = implode("\n", [$request->getMethod(), $canonicalPath, '', $canonicalHeaders, $signedHeaders, hash('sha256', '')]);
        $signature = hash_hmac('sha256', implode("\n", ['AWS4-HMAC-SHA256', $dateTime, $scope, hash('sha256', $canonical)]), $key);
        $this->previousSignature = $signature;

        return $request->withHeader('authorization', 'AWS4-HMAC-SHA256 Credential=' . $this->accessKeyId . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature);
    }

    /** @param array<string, mixed>|null $event Null is the final signed empty frame. */
    public function frame(?array $event, \DateTimeImmutable $time): string
    {
        if ($this->previousSignature === null) {
            throw new \LogicException('Sign the Nova Sonic request before sending its event frames.');
        }
        $payload = '';
        if ($event !== null) {
            $headers = AwsEventStreamEncoder::textHeader(':message-type', 'event')
                . AwsEventStreamEncoder::textHeader(':event-type', 'chunk')
                . AwsEventStreamEncoder::textHeader(':content-type', 'application/json');
            $payload = AwsEventStreamEncoder::frame($headers, Json::encode(['bytes' => base64_encode(Json::encode($event))]));
        }
        [$dateTime, $scope, $key] = $this->parameters($time);
        $dateHeader = AwsEventStreamEncoder::timestampHeader(':date', $time->getTimestamp() * 1_000);
        $toSign = implode("\n", [
            'AWS4-HMAC-SHA256-PAYLOAD', $dateTime, $scope, $this->previousSignature,
            hash('sha256', $dateHeader), hash('sha256', $payload),
        ]);
        $signature = hash_hmac('sha256', $toSign, $key, true);
        $this->previousSignature = bin2hex($signature);

        return AwsEventStreamEncoder::frame(AwsEventStreamEncoder::binaryHeader(':chunk-signature', $signature) . $dateHeader, $payload);
    }

    /** @return array{string, string, string} */
    private function parameters(\DateTimeImmutable $time): array
    {
        $dateTime = $time->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $date = substr($dateTime, 0, 8);
        $key = hash_hmac('sha256', $date, 'AWS4' . $this->secretAccessKey, true);
        $key = hash_hmac('sha256', $this->region, $key, true);
        $key = hash_hmac('sha256', self::SERVICE, $key, true);

        return [$dateTime, $date . '/' . $this->region . '/' . self::SERVICE . '/aws4_request', hash_hmac('sha256', 'aws4_request', $key, true)];
    }
}
