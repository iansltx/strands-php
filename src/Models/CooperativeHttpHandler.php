<?php

declare(strict_types=1);

namespace Strands\Models;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Request;
use Amp\Http\Client\SocketException;
use Amp\Http\Client\TimeoutException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Utils;
use Psr\Http\Message\RequestInterface;
use Strands\Runtime\CancellationScope;

use function Amp\async;
use function Amp\delay;

/** @internal Guzzle handler for model calls that run alongside tool tasks in the harness. */
final class CooperativeHttpHandler
{
    private readonly DelegateHttpClient $client;

    public function __construct(?DelegateHttpClient $client = null)
    {
        $this->client = $client ?? (new HttpClientBuilder())->followRedirects(0)->retry(0)->build();
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $proxy = $options['proxy'] ?? null;
        $uri = $request->getUri();
        if (
            (is_string($proxy) && $proxy !== '') ||
            (is_array($proxy) && isset($proxy[$uri->getScheme()]) && !Utils::isHostInNoProxy($uri->getHost(), $proxy['no'] ?? []))
        ) {
            return Utils::chooseHandler()($request, $options);
        }
        $cancellation = new DeferredCancellation();
        $parent = CancellationScope::current();
        $signal = $cancellation->getCancellation();
        if ($parent !== null) {
            $signal = new CompositeCancellation($parent, $signal);
        }
        $settlement = new DeferredFuture();
        $promise = new Promise(static function () use ($settlement): void {
            $settlement->getFuture()->await();
        }, $cancellation->cancel(...));
        async(function () use ($request, $options, $cancellation, $signal, $promise, $settlement): void {
            try {
                $delay = $options['delay'] ?? 0;
                if ($delay > 0) {
                    delay($delay / 1_000, cancellation: $signal);
                }
                $response = $this->send($request, $options, $cancellation, $signal);
                $promise->resolve($response);
            } catch (\Throwable $error) {
                if ($promise->getState() === PromiseInterface::PENDING) {
                    $promise->reject($error);
                }
            } finally {
                $settlement->complete(null);
            }
        });
        return $promise;
    }

    /** @param array<string, mixed> $options */
    private function send(RequestInterface $original, array $options, DeferredCancellation $cancellation, Cancellation $signal): Response
    {
        $method = $original->getMethod();
        if ($method === '') {
            throw new \InvalidArgumentException('An HTTP request must specify a method.');
        }
        $request = new Request((string) $original->getUri(), $method, (string) $original->getBody());
        $request->setHeaders($original->getHeaders());
        $request->setTransferTimeout($options['timeout'] ?? 0.0);
        $request->setInactivityTimeout($options['read_timeout'] ?? 0.0);
        $request->setBodySizeLimit(0);
        if (isset($options['connect_timeout'])) {
            $request->setTcpConnectTimeout($options['connect_timeout']);
            $request->setTlsHandshakeTimeout($options['connect_timeout']);
        }
        try {
            $response = $this->client->request($request, $signal);
            $body = ($options['stream'] ?? false) === true && ($response->getStatus() < 400 || ($options['http_errors'] ?? true) === false)
                ? new CooperativeResponseBody($response->getBody(), $cancellation, $signal)
                : $response->getBody()->buffer($signal);
        } catch (SocketException | TimeoutException $error) {
            throw new ConnectException($error->getMessage(), $original, $error);
        } catch (HttpException $error) {
            throw new RequestException($error->getMessage(), $original, previous: $error);
        }

        return new Response(
            $response->getStatus(),
            $response->getHeaders(),
            $body,
            $response->getProtocolVersion(),
            $response->getReason(),
        );
    }
}
