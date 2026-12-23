<?php

namespace App\Services\Ai;

use App\Enums\AiFailure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Checks access to a search data service. Only free requests are allowed here. */
final class DataServiceCheck
{
    /** False when the service has no free request: its key can be stored but not confirmed. */
    public static function isAvailable(string $driver): bool
    {
        return config("ai_gateway.drivers.{$driver}.account_url") !== null;
    }

    /**
     * @param  array<string, string>  $credentials
     * @return string|null account balance in USD
     *
     * @throws AiCallFailed
     */
    public function balance(string $driver, #[\SensitiveParameter] array $credentials): ?string
    {
        try {
            $response = Http::timeout((int) config('ai_gateway.timeouts.model_list'))
                ->acceptJson()
                ->withBasicAuth($credentials['login'] ?? '', $credentials['password'] ?? '')
                ->get((string) config("ai_gateway.drivers.{$driver}.account_url"));
        } catch (ConnectionException) {
            throw new AiCallFailed(AiFailure::Network);
        }

        // The service reports most errors in the body, with HTTP 200.
        $code = $response->json('tasks.0.status_code') ?? $response->json('status_code');

        if ($response->successful() && (int) $code === 20000) {
            $balance = $response->json('tasks.0.result.0.money.balance');

            return is_numeric($balance) ? number_format((float) $balance, 4, '.', '') : null;
        }

        throw new AiCallFailed(self::failure((int) $code, $response->status()), $response->status());
    }

    /** Codes of the service itself; they arrive in the body, mostly with HTTP 200. */
    public static function failure(int $code, int $httpStatus = 200): AiFailure
    {
        return match (true) {
            $httpStatus === 401, in_array($code, [40100, 40104], true) => AiFailure::InvalidKey,
            $httpStatus === 402, in_array($code, [40200, 40210], true) => AiFailure::NoCredits,
            $httpStatus === 429, $code === 40202 => AiFailure::RateLimited,
            $httpStatus >= 500, $code >= 50000 => AiFailure::Overloaded,
            default => AiFailure::ProviderRejected,
        };
    }
}
