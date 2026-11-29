<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Amp\ByteStream\Payload;
use Amp\ByteStream\ReadableIterableStream;
use Amp\Cancellation;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\Http\Client\StreamedContent;
use Amp\Pipeline\DisposedException;
use Amp\Pipeline\Queue;
use Amp\TimeoutCancellation;
use Psr\Http\Message\RequestInterface;
use Revolt\EventLoop;
use Strands\Exceptions\ConfigurationException;
use Strands\Exceptions\ModelException;
use Strands\Exceptions\ModelThrottledError;
use Strands\Models\AwsEventStreamDecoder;
use Strands\Support\Json;

use function Amp\async;

/** Sends and receives Smithy event frames over a single open Bedrock HTTP/2 stream. */
final class NovaSonicHttpTransport implements JsonTransport
{
    private readonly DelegateHttpClient $http;
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;
    private ?NovaSonicSigner $signer = null;
    private ?DeferredCancellation $abort = null;
    /** @var Queue<string>|null */
    private ?Queue $outgoing = null;
    /** @var Future<Response>|null */
    private ?Future $response = null;
    /** @var DeferredFuture<null>|null */
    private ?DeferredFuture $uploadFinished = null;
    private ?ReadableIterableStream $upload = null;
    private ?Payload $download = null;
    private string $buffer = '';

    /** @param (callable(): \DateTimeImmutable)|null $now */
    public function __construct(
        private readonly string $region,
        private readonly ?string $accessKeyId = null,
        #[\SensitiveParameter] private readonly ?string $secretAccessKey = null,
        #[\SensitiveParameter] private readonly ?string $sessionToken = null,
        ?DelegateHttpClient $http = null,
        ?callable $now = null,
    ) {
        $this->http = $http ?? (new HttpClientBuilder())->followRedirects(0)->retry(0)->build();
        $this->now = $now === null ? static fn (): \DateTimeImmutable => new \DateTimeImmutable() : \Closure::fromCallable($now);
    }

    public function connect(RequestInterface $request, ?Cancellation $cancellation = null): void
    {
        if ($this->response !== null) {
            throw new \LogicException('The Nova Sonic transport is already connected.');
        }
        $cancellation?->throwIfRequested();
        $accessKeyId = $this->accessKeyId ?? (getenv('AWS_ACCESS_KEY_ID') ?: '');
        $secret = $this->secretAccessKey ?? (getenv('AWS_SECRET_ACCESS_KEY') ?: '');
        if ($accessKeyId === '' || $secret === '') {
            throw new ConfigurationException('Nova Sonic requires an AWS access key and secret key.');
        }
        $signer = new NovaSonicSigner($this->region, $accessKeyId, $secret, $this->sessionToken ?? (getenv('AWS_SESSION_TOKEN') ?: null));
        $signed = $signer->signRequest($request, ($this->now)());
        $outgoing = new Queue(24);
        $uploadFinished = new DeferredFuture();
        $endUpload = static function () use ($uploadFinished): void {
            if (!$uploadFinished->isComplete()) {
                $uploadFinished->complete(null);
            }
        };
        $chunks = static function () use ($outgoing, $endUpload): \Generator {
            try {
                yield from $outgoing->iterate();
            } finally {
                $endUpload();
            }
        };
        $upload = new ReadableIterableStream($chunks());
        $upload->onClose($endUpload);
        $abort = new DeferredCancellation();
        $subscription = $cancellation?->subscribe($abort->cancel(...));
        $wire = new Request(
            (string) $signed->getUri(),
            'POST',
            StreamedContent::fromStream($upload, contentType: NovaSonicSigner::MEDIA_TYPE),
        );
        $wire->setHeaders($signed->getHeaders());
        $wire->setProtocolVersions(['2']);
        $wire->setTransferTimeout(0);
        $wire->setInactivityTimeout(0);
        $wire->setBodySizeLimit(0);
        $this->signer = $signer;
        $this->abort = $abort;
        $this->outgoing = $outgoing;
        $this->upload = $upload;
        $this->uploadFinished = $uploadFinished;
        $this->response = async(function () use ($wire, $abort, $upload, $cancellation, $subscription): Response {
            try {
                $response = $this->http->request($wire, $abort->getCancellation());
                if ($response->getStatus() !== 200) {
                    $body = $response->getBody();
                    try {
                        $detail = $body->buffer(new TimeoutCancellation(2), 65_536);
                    } finally {
                        $body->close();
                    }
                    $message = sprintf('Nova Sonic HTTP %d: %s', $response->getStatus(), $detail);
                    throw match ($response->getStatus()) {
                        408 => new ConnectionTimeoutError($message),
                        429 => new ModelThrottledError($message),
                        default => new ModelException($message),
                    };
                }

                return $response;
            } catch (\Throwable $error) {
                $upload->close();
                throw $error;
            } finally {
                if ($cancellation !== null && $subscription !== null) {
                    $cancellation->unsubscribe($subscription);
                }
            }
        });
        $this->response->ignore();
    }

    public function send(array $event): void
    {
        $signer = $this->signer ?? throw new \LogicException('Connect Nova Sonic before sending events.');
        $outgoing = $this->outgoing ?? throw new \LogicException('Nova Sonic input is closed.');
        if ($this->response?->isComplete()) {
            $this->response->await();
        }
        $deadline = new DeferredCancellation();
        $timer = EventLoop::delay(5, static fn () => $deadline->cancel());
        $timeout = $deadline->getCancellation();
        try {
            $outgoing->pushAsync($signer->frame($event, ($this->now)()))->await($timeout);
        } catch (DisposedException $error) {
            $this->response?->await($timeout);
            throw new ModelException('Nova Sonic closed its input stream.', previous: $error);
        } finally {
            EventLoop::cancel($timer);
        }
    }

    public function receive(?Cancellation $cancellation = null): ?array
    {
        $response = $this->response;
        if ($response === null) {
            return null;
        }
        $body = $this->download ??= $response->await($cancellation)->getBody();
        while (true) {
            $frame = AwsEventStreamDecoder::takeFrame($this->buffer);
            if ($frame === null) {
                $chunk = $body->read($cancellation);
                if ($chunk === null) {
                    if ($this->buffer !== '') {
                        throw new ModelException('Nova Sonic closed with an incomplete AWS event stream frame.');
                    }
                    return null;
                }
                $this->buffer .= $chunk;
                continue;
            }
            $message = AwsEventStreamDecoder::decodeEvent($frame);
            if ($message === null) {
                continue;
            }
            $payload = Json::decodeObject($message);
            $bytes = $payload['chunk']['bytes'] ?? null;
            if (!is_string($bytes) || ($json = base64_decode($bytes, true)) === false) {
                throw new ModelException('Nova Sonic returned a malformed event chunk.');
            }

            return Json::decodeObject($json);
        }
    }

    public function close(): void
    {
        $outgoing = $this->outgoing;
        $upload = $this->upload;
        $signer = $this->signer;
        if ($outgoing === null || $upload === null || $signer === null) {
            return;
        }
        $this->outgoing = null;
        $deadline = new DeferredCancellation();
        $timer = EventLoop::delay(0.5, static fn () => $deadline->cancel());
        try {
            if (!$upload->isClosed()) {
                $timeout = $deadline->getCancellation();
                $outgoing->pushAsync($signer->frame(null, ($this->now)()))->await($timeout);
                $outgoing->complete();
                $this->uploadFinished?->getFuture()->await($timeout);
                $this->response?->await($timeout)->getTrailers()->await($timeout);
            }
        } catch (\Exception) {
            // A peer that has already stopped reading cannot acknowledge the input close.
        } finally {
            EventLoop::cancel($timer);
            $this->abort?->cancel();
            $upload->close();
            $this->download?->close();
            $this->signer = null;
            $this->abort = null;
            $this->response = null;
            $this->upload = null;
            $this->uploadFinished = null;
            $this->download = null;
            $this->buffer = '';
        }
    }
}
