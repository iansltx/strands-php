<?php

declare(strict_types=1);

namespace Strands\Support;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Aws\Configuration\ConfigurationResolver;
use Aws\Credentials\CredentialProvider;
use Aws\Credentials\Credentials;
use Aws\Credentials\CredentialsInterface;
use Aws\Exception\CredentialsException;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Strands\Exceptions\ConfigurationException;
use Strands\Models\CooperativeHttpHandler;
use Strands\Runtime\CancellationScope;

/** @internal Resolves explicit credentials before invoking the AWS SDK provider chain. */
final class AwsCredentialProvider
{
    private readonly ?CredentialsInterface $fixed;
    private readonly bool $incomplete;

    /** @var (\Closure(): PromiseInterface)|null */
    private ?\Closure $chain = null;

    public function __construct(
        #[\SensitiveParameter] ?string $accessKeyId = null,
        #[\SensitiveParameter] ?string $secretAccessKey = null,
        #[\SensitiveParameter] ?string $sessionToken = null,
        private readonly ?string $region = null,
    ) {
        $id = $accessKeyId ?: self::environment('AWS_ACCESS_KEY_ID');
        $secret = $secretAccessKey ?: self::environment('AWS_SECRET_ACCESS_KEY');
        $token = $sessionToken ?? self::environment('AWS_SESSION_TOKEN');
        $this->incomplete = ($id === null) !== ($secret === null);
        $this->fixed = $id !== null && $secret !== null ? new Credentials($id, $secret, $token ?: null) : null;
    }

    public static function region(?string $explicit, string $default = ''): string
    {
        $region = $explicit ?: self::environment('AWS_REGION') ?: self::environment('AWS_DEFAULT_REGION');
        if ($region !== null) {
            return $region;
        }
        $configured = ConfigurationResolver::ini('region', 'string');

        return is_string($configured) && $configured !== '' ? $configured : $default;
    }

    public function credentials(?Cancellation $signal = null): CredentialsInterface
    {
        $parent = CancellationScope::current();
        $signal = $signal === null ? $parent : ($parent === null ? $signal : new CompositeCancellation($parent, $signal));
        $signal?->throwIfRequested();
        if ($this->fixed !== null) {
            return $this->fixed;
        }
        if ($this->incomplete) {
            throw new ConfigurationException('AWS access key ID and secret access key must be configured together.');
        }
        $resolve = function (): mixed {
            if ($this->chain === null) {
                $client = new Client([
                    'handler' => HandlerStack::create(new CooperativeHttpHandler()),
                    'allow_redirects' => false,
                    'http_errors' => false,
                ]);
                $this->chain = \Closure::fromCallable(CredentialProvider::defaultProvider([
                    'region' => $this->region,
                    'client' => $client->sendAsync(...),
                ]));
            }

            return ($this->chain)()->wait();
        };
        try {
            $credentials = $signal === null ? $resolve() : CancellationScope::run($signal, $resolve);
        } catch (CredentialsException $error) {
            $signal?->throwIfRequested();
            throw new ConfigurationException('AWS credentials could not be resolved from the configured credential sources.', 0, $error);
        }
        $signal?->throwIfRequested();
        if (!$credentials instanceof CredentialsInterface || $credentials->isExpired()) {
            throw new ConfigurationException('The AWS credential provider did not return valid credentials.');
        }

        return $credentials;
    }

    private static function environment(string $key): ?string
    {
        $value = getenv($key);

        return $value === false || $value === '' ? null : $value;
    }
}
