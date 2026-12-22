<?php

namespace App\Services\Ai\Sdk;

use App\Enums\AiFailure;
use App\Services\Ai\AiCall;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiTransport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Ai;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

/** The only class that knows the Laravel AI SDK. The key always comes from the caller, never from configuration. */
final class LaravelAiTransport implements AiTransport
{
    public function send(AiCall $call, string $driver, #[\SensitiveParameter] string $apiKey, string $connectionName): array
    {
        try {
            $response = GatewayAgent::for($call)->prompt(
                $call->prompt,
                // Rebuilt on every call, so a replaced key takes effect in long-running queue workers.
                provider: Ai::build(['name' => $connectionName, 'driver' => $driver, 'key' => $apiKey]),
                model: $call->model->model_id,
                timeout: (int) config('ai_gateway.timeouts.request'),
            );
        } catch (Throwable $exception) {
            throw $this->failure($exception);
        }

        $data = $response->structured ?? null;

        return [
            'data' => is_array($data) && $data !== [] ? $data : null,
            'input_tokens' => $response->usage->inputTokens,
            'output_tokens' => $response->usage->outputTokens,
            'thinking_tokens' => $response->usage->reasoningTokens ?? null,
        ];
    }

    public function listModels(string $driver, #[\SensitiveParameter] string $apiKey): array
    {
        $request = Http::timeout((int) config('ai_gateway.timeouts.model_list'))->acceptJson();
        $url = (string) config("ai_gateway.drivers.{$driver}.models_url");

        try {
            return $driver === 'gemini'
                ? $this->geminiModels($request->withHeaders(['x-goog-api-key' => $apiKey])->get($url, ['pageSize' => 1000])->throw()->json())
                : $this->anthropicModels($request->withHeaders([
                    'x-api-key' => $apiKey,
                    'anthropic-version' => '2023-06-01',
                ])->get($url, ['limit' => 1000])->throw()->json());
        } catch (Throwable $exception) {
            throw $this->failure($exception);
        }
    }

    /** @return list<array{id: string, name: string}> */
    private function anthropicModels(mixed $body): array
    {
        return array_values(array_map(
            static fn (array $model): array => ['id' => $model['id'], 'name' => $model['display_name'] ?? $model['id']],
            $body['data'] ?? [],
        ));
    }

    /** @return list<array{id: string, name: string}> */
    private function geminiModels(mixed $body): array
    {
        $textModels = array_filter(
            $body['models'] ?? [],
            static fn (array $model): bool => in_array('generateContent', $model['supportedGenerationMethods'] ?? [], true),
        );

        return array_values(array_map(static function (array $model): array {
            $id = preg_replace('#^models/#', '', $model['name']);

            return ['id' => $id, 'name' => $model['displayName'] ?? $id];
        }, $textModels));
    }

    private function failure(Throwable $exception): AiCallFailed
    {
        if ($exception instanceof ProviderConnectionException || $exception instanceof ConnectionException) {
            return new AiCallFailed(AiFailure::Network, mayHaveBeenCharged: true);
        }

        $request = $exception instanceof RequestException ? $exception : $exception->getPrevious();
        $response = $request instanceof RequestException ? $request->response : null;
        $status = $response?->status();
        // Google answers 400 to a malformed key, so the status alone is not enough.
        $badKey = in_array($status, [401, 403], true)
            || collect($response?->json('error.details') ?? [])->contains('reason', 'API_KEY_INVALID');

        return match (true) {
            $exception instanceof InsufficientCreditsException => new AiCallFailed(AiFailure::NoCredits, $status),
            $badKey => new AiCallFailed(AiFailure::InvalidKey, $status),
            $exception instanceof RateLimitedException, $status === 429 => new AiCallFailed(AiFailure::RateLimited, $status),
            $exception instanceof ProviderOverloadedException, $status !== null && $status >= 500 => new AiCallFailed(AiFailure::Overloaded, $status),
            $status === 404 => new AiCallFailed(AiFailure::ModelUnavailable, $status),
            $status !== null => new AiCallFailed(AiFailure::ProviderRejected, $status),
            // No HTTP answer is known, for example the response could not be parsed: assume it was billed.
            default => new AiCallFailed(AiFailure::ProviderRejected, mayHaveBeenCharged: true),
        };
    }
}
