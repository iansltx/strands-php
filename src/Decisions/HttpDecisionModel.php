<?php

declare(strict_types=1);

namespace Strands\Decisions;

use Amp\CompositeCancellation;
use Amp\TimeoutCancellation;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Strands\Agent\CancellationSignal;
use Strands\Exceptions\ModelException;
use Strands\Models\CooperativeHttpHandler;
use Strands\Runtime\CancellationBridge;
use Strands\Support\AwsSignatureV4;
use Strands\Telemetry\Telemetry;

/** A System One model hosted at a configured HTTP endpoint. */
class HttpDecisionModel extends SystemOneDecisionModel
{
    private readonly ClientInterface $client;
    private readonly UriInterface $endpoint;
    /** @var (\Closure(RequestInterface): RequestInterface)|null */
    private readonly ?\Closure $auth;

    /**
     * @param array<string, string> $headers Static endpoint headers.
     * @param (callable(RequestInterface): RequestInterface)|null $auth Per-request authentication.
     */
    public function __construct(
        string $endpoint,
        ?callable $auth = null,
        #[\SensitiveParameter] private readonly array $headers = [],
        private readonly bool $allowInsecureHttp = false,
        float $defaultMinConfidence = 0.5,
        private readonly float $timeout = 60.0,
        ?ClientInterface $client = null,
        ?string $modelId = null,
        string $providerName = 'http',
        ?int $maxQuestions = null,
        ?Telemetry $telemetry = null,
    ) {
        parent::__construct($providerName, $modelId, $defaultMinConfidence, $maxQuestions, $telemetry);
        if (!is_finite($timeout) || $timeout <= 0 || $timeout > 2_147_483.647) {
            throw new \InvalidArgumentException('The decision request timeout must be positive and no greater than 2147483.647 seconds.');
        }
        try {
            $this->endpoint = new Uri(trim($endpoint));
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException('The decision endpoint must be a valid URL.');
        }
        $this->validateEndpoint($this->endpoint);
        try {
            new Request('POST', $this->endpoint, $headers);
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException('Decision endpoint headers contain an invalid name or value.');
        }
        $this->auth = $auth === null ? null : \Closure::fromCallable($auth);
        $this->requireSecureEndpoint($this->endpoint);
        $this->client = $client ?? new Client(['handler' => HandlerStack::create(new CooperativeHttpHandler())]);
    }

    /** @return \Closure(RequestInterface): RequestInterface */
    public static function sigV4Auth(
        string $service,
        ?string $region = null,
        #[\SensitiveParameter] ?string $accessKeyId = null,
        #[\SensitiveParameter] ?string $secretAccessKey = null,
        #[\SensitiveParameter] ?string $sessionToken = null,
    ): \Closure {
        return (new AwsSignatureV4($service, $region, $accessKeyId, $secretAccessKey, $sessionToken))->sign(...);
    }

    protected function request(string $body, ?CancellationSignal $cancellationSignal): ResponseInterface
    {
        $deadline = new TimeoutCancellation($this->timeout);
        $bridge = $cancellationSignal === null ? null : new CancellationBridge($cancellationSignal);
        $cancellation = $bridge === null ? $deadline : new CompositeCancellation($deadline, $bridge->cancellation());
        $started = hrtime(true);
        try {
            $request = (new Request('POST', $this->endpoint, $this->headers, $body))
                ->withHeader('Content-Type', 'application/json')->withHeader('Accept', 'application/json');
            if ($this->auth !== null) {
                try {
                    $request = ($this->auth)($request);
                    $this->validateEndpoint($request->getUri());
                    $this->requireSecureEndpoint($request->getUri());
                } catch (\Throwable $error) {
                    throw new ModelException('Decision endpoint authentication failed.', previous: $error);
                }
            }
            $remaining = $this->timeout - (hrtime(true) - $started) / 1e9;
            if ($remaining <= 0) {
                throw new ModelException('The decision request timed out.');
            }
            $cancellation->throwIfRequested();
            $promise = $this->client->sendAsync($request, ['allow_redirects' => false, 'http_errors' => false, 'timeout' => $remaining]);
            $subscription = $cancellation->subscribe($promise->cancel(...));
            try {
                $response = $promise->wait();
                $cancellation->throwIfRequested();
            } finally {
                $cancellation->unsubscribe($subscription);
            }
        } catch (ModelException $error) {
            throw $error;
        } catch (\Throwable $error) {
            self::checkCancellation($cancellationSignal);
            $message = $deadline->isRequested() ? 'The decision request timed out.' : 'The decision request failed.';
            throw new ModelException($message, previous: $error);
        } finally {
            $bridge?->close();
        }
        if (!$response instanceof ResponseInterface) {
            throw new ModelException('The HTTP client returned no decision response.');
        }
        if ($response->getStatusCode() >= 300 && $response->getStatusCode() < 400) {
            throw new ModelException('The decision endpoint redirected the request.', $response->getStatusCode());
        }

        return $response;
    }

    protected function httpError(int $status, string $body): ModelException
    {
        if (in_array($status, [401, 403], true) && ($this->auth !== null || $this->headers !== [])) {
            return new ModelException(sprintf('Decision endpoint rejected the credentials or permissions (HTTP %d).', $status), $status);
        }

        return parent::httpError($status, $body);
    }

    protected static function apiKey(#[\SensitiveParameter] ?string $apiKey, string $variable): string
    {
        $value = trim($apiKey ?? '');
        if ($value === '') {
            $environment = getenv($variable);
            $value = $environment === false ? '' : trim($environment);
        }
        if ($value === '') {
            throw new \InvalidArgumentException('Supply a decision API key or set ' . $variable . '.');
        }

        return $value;
    }

    private function validateEndpoint(UriInterface $uri): void
    {
        if (!in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === '' || $uri->getUserInfo() !== '') {
            throw new \InvalidArgumentException('The decision endpoint requires an HTTP(S) URL without embedded credentials.');
        }
    }

    private function requireSecureEndpoint(UriInterface $uri): void
    {
        if (
            ($this->auth !== null || $this->headers !== []) && !$this->allowInsecureHttp && $uri->getScheme() !== 'https'
            && !in_array(strtolower($uri->getHost()), ['localhost', '127.0.0.1', '[::1]'], true)
        ) {
            throw new \InvalidArgumentException('Decision endpoint authentication requires HTTPS or a loopback host.');
        }
    }
}
