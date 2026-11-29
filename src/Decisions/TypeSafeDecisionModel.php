<?php

declare(strict_types=1);

namespace Strands\Decisions;

use GuzzleHttp\ClientInterface;
use Strands\Telemetry\Telemetry;

final class TypeSafeDecisionModel extends HttpDecisionModel
{
    public function __construct(
        #[\SensitiveParameter] ?string $apiKey = null,
        ?string $modelId = null,
        float $defaultMinConfidence = 0.5,
        ?ClientInterface $client = null,
        ?Telemetry $telemetry = null,
    ) {
        parent::__construct(
            'https://api.typesafe.ai/v1/systemone',
            headers: ['Authorization' => 'Bearer ' . self::apiKey($apiKey, 'TYPESAFE_API_KEY')],
            defaultMinConfidence: $defaultMinConfidence,
            client: $client,
            modelId: trim($modelId ?? '') ?: 'jev-latest',
            providerName: 'typesafe',
            telemetry: $telemetry,
        );
    }
}
