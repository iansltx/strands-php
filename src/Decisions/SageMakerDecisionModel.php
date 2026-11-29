<?php

declare(strict_types=1);

namespace Strands\Decisions;

use GuzzleHttp\ClientInterface;
use Strands\Support\AwsCredentialProvider;
use Strands\Telemetry\Telemetry;

final class SageMakerDecisionModel extends HttpDecisionModel
{
    public function __construct(
        string $endpointName,
        ?string $region = null,
        #[\SensitiveParameter] ?string $accessKeyId = null,
        #[\SensitiveParameter] ?string $secretAccessKey = null,
        #[\SensitiveParameter] ?string $sessionToken = null,
        float $defaultMinConfidence = 0.5,
        ?ClientInterface $client = null,
        ?string $endpoint = null,
        ?Telemetry $telemetry = null,
    ) {
        $name = trim($endpointName);
        if (preg_match('/\A[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\z/', $name) !== 1) {
            throw new \InvalidArgumentException('A valid SageMaker endpoint name is required.');
        }
        $region = AwsCredentialProvider::region($region, 'us-east-1');
        $suffix = str_starts_with($region, 'cn-') ? 'amazonaws.com.cn' : 'amazonaws.com';
        $endpoint ??= sprintf('https://runtime.sagemaker.%s.%s', $region, $suffix);
        parent::__construct(
            rtrim($endpoint, '/') . '/endpoints/' . $name . '/invocations',
            auth: self::sigV4Auth('sagemaker', $region, $accessKeyId, $secretAccessKey, $sessionToken),
            defaultMinConfidence: $defaultMinConfidence,
            timeout: 70.0,
            client: $client,
            providerName: 'sagemaker',
            telemetry: $telemetry,
        );
    }
}
