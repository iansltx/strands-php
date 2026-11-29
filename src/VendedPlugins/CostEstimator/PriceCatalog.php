<?php

declare(strict_types=1);

namespace Strands\VendedPlugins\CostEstimator;

use Strands\Support\Json;

/** @internal The base token rates and ordered model match rules from GenAI Prices. */
final class PriceCatalog
{
    private const array PROVIDERS = [
        'anthropic' => 'anthropic',
        'bedrock' => 'aws',
        'google' => 'google',
        'mistral' => 'mistral',
        'openai' => 'openai',
    ];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $catalog = null;

    /** @return array{?ModelPrice, ?string} */
    public static function find(?string $providerName, string $modelId): array
    {
        $providerId = self::PROVIDERS[$providerName ?? ''] ?? null;
        $reference = strtolower($modelId);
        if ($providerName === 'litellm' && str_contains($reference, '/')) {
            [$providerId, $reference] = explode('/', $reference, 2);
        } elseif ($providerId === null && $providerName !== 'litellm') {
            return [null, null];
        }

        $catalog = self::$catalog ??= self::load();
        $provider = self::provider($catalog, $providerId, $reference);
        if ($provider === null) {
            return [null, null];
        }

        $model = self::findModel($catalog, $provider, $reference);
        if ($model === null) {
            $normalized = self::expandCompactDate($reference);
            if ($normalized !== $reference) {
                $model = self::findModel($catalog, $provider, $normalized);
            }
        }
        if ($model === null || !is_string($model['id'] ?? null)) {
            return [null, null];
        }

        $rates = self::currentRates($model);
        if ($rates === null) {
            return [null, null];
        }

        return [
            new ModelPrice($modelId, $rates[0], $rates[1], $rates[2], $rates[3], $providerName),
            'genai-prices:' . $provider . '/' . $model['id'],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function load(): array
    {
        $json = file_get_contents(__DIR__ . '/genai-prices.json');
        if ($json === false) {
            throw new \RuntimeException('The GenAI Prices catalog could not be read.');
        }

        $data = Json::decodeObject($json)['providers'] ?? null;
        if (!is_array($data)) {
            throw new \UnexpectedValueException('The GenAI Prices catalog must contain providers.');
        }

        $providers = [];
        foreach ($data as $provider) {
            if (is_array($provider) && is_string($provider['id'] ?? null)) {
                $providers[$provider['id']] = $provider;
            }
        }

        return $providers;
    }

    /** @param array<string, array<string, mixed>> $catalog */
    private static function provider(array $catalog, ?string $explicit, string $reference): ?string
    {
        if ($explicit !== null) {
            $explicit = trim($explicit);
            if (isset($catalog[$explicit])) {
                return $explicit;
            }
        }
        foreach ($catalog as $providerId => $provider) {
            if ($explicit === null) {
                if (self::matches($provider['modelMatch'] ?? null, $reference)) {
                    return $providerId;
                }
            } elseif (self::matches($provider['providerMatch'] ?? null, $explicit)) {
                return $providerId;
            }
        }

        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $catalog
     * @return array<string, mixed>|null
     */
    private static function findModel(array $catalog, string $provider, string $reference): ?array
    {
        $fallback = $catalog[$provider]['fallback'] ?? [];
        foreach ([$provider, ...(is_array($fallback) ? $fallback : [])] as $id) {
            $models = $catalog[$id]['models'] ?? null;
            if (!is_array($models)) {
                continue;
            }
            foreach ($models as $model) {
                if (is_array($model) && self::matches($model['match'] ?? null, $reference)) {
                    return $model;
                }
            }
        }

        return null;
    }

    private static function matches(mixed $clause, string $text): bool
    {
        if (!is_array($clause)) {
            return false;
        }
        $rule = array_key_first($clause);
        $value = $rule !== null ? $clause[$rule] : null;
        if (is_array($value)) {
            $test = static fn (mixed $part): bool => self::matches($part, $text);

            return match ($rule) {
                'or' => array_any($value, $test),
                'and' => array_all($value, $test),
                default => false,
            };
        }
        if (!is_string($value)) {
            return false;
        }

        return match ($rule) {
            'regex' => preg_match('~' . str_replace('~', '\\~', $value) . '~', $text) === 1,
            'equals' => $text === strtolower($value),
            'contains' => str_contains($text, strtolower($value)),
            'starts_with' => str_starts_with($text, strtolower($value)),
            'ends_with' => str_ends_with($text, strtolower($value)),
            default => false,
        };
    }

    private static function expandCompactDate(string $reference): string
    {
        return preg_replace_callback('/-(20\d{2})(\d{2})(\d{2})(?=-|:|$)/', static function (array $matches): string {
            return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])
                ? '-' . $matches[1] . '-' . $matches[2] . '-' . $matches[3] : $matches[0];
        }, $reference) ?? $reference;
    }

    /**
     * @param array<string, mixed> $model
     * @return array{float, float, ?float, ?float}|null
     */
    private static function currentRates(array $model): ?array
    {
        $prices = $model['prices'] ?? null;
        if (!is_array($prices) || $prices === []) {
            return null;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $selected = $prices[array_key_first($prices)];
        foreach (array_reverse($prices) as $option) {
            if (is_array($option) && self::isActive($option, $now)) {
                $selected = $option;
                break;
            }
        }
        $rates = is_array($selected) ? ($selected['rates'] ?? null) : null;
        if (!is_array($rates) || !is_numeric($rates[0] ?? null) || !is_numeric($rates[1] ?? null)) {
            return null;
        }

        return [(float) $rates[0], (float) $rates[1], is_numeric($rates[2] ?? null) ? (float) $rates[2] : null,
            is_numeric($rates[3] ?? null) ? (float) $rates[3] : null];
    }

    /** @param array<string, mixed> $option */
    private static function isActive(array $option, \DateTimeImmutable $now): bool
    {
        $since = $option['since'] ?? null;
        if (is_string($since)) {
            return $now->format('Y-m-d') >= $since;
        }
        $window = $option['utcWindow'] ?? null;
        if (is_array($window) && is_string($window[0] ?? null) && is_string($window[1] ?? null)) {
            [$start, $end] = $window;
            $time = $now->format('H:i:s');

            return $end < $start ? $time >= $start || $time < $end : $time >= $start && $time < $end;
        }

        return true;
    }
}
