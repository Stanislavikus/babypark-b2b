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
use Laravel\Ai\Responses\Data\Step;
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
                timeout: (int) config($call->usesWeb() ? 'ai_gateway.web_tools.timeout' : 'ai_gateway.timeouts.request'),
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
            ...($call->usesWeb() ? $this->webUse($response->steps ?? []) : []),
        ];
    }

    /**
     * What the model did by itself with the tools of its provider: how many searches are billed, and the text of every page it read.
     *
     * @param  iterable<int, Step>  $steps
     * @return array{web_searches: int, pages: array<string, string>}
     */
    private function webUse(iterable $steps): array
    {
        $searches = 0;
        $pages = [];

        foreach ($steps as $step) {
            foreach ($step->providerToolCalls as $call) {
                $block = $call->data;
                if ($call->type === 'server_tool_use' && ($block['name'] ?? null) === 'web_search') {
                    $searches++;
                }
                $page = $block['content'] ?? null;
                if ($call->type === 'web_fetch_tool_result' && is_array($page) && filled($page['url'] ?? null)) {
                    // A PDF comes as binary data: it is not a text a quote can be checked against, so it is kept as unread.
                    $pages[(string) $page['url']] = ($page['content']['source']['type'] ?? null) === 'text' ? (string) ($page['content']['source']['data'] ?? '') : '';
                }
            }
        }

        return ['web_searches' => $searches, 'pages' => $pages];
    }

    public function listModels(string $driver, #[\SensitiveParameter] string $apiKey): array
    {
        $request = Http::timeout((int) config('ai_gateway.timeouts.model_list'))->acceptJson();
        $url = (string) config("ai_gateway.drivers.{$driver}.models_url");

        try {
            return match ($driver) {
                'gemini' => $this->geminiModels($request->withHeaders(['x-goog-api-key' => $apiKey])->get($url, ['pageSize' => 1000])->throw()->json()),
                'openai' => $this->openAiModels($request->withToken($apiKey)->get($url)->throw()->json()),
                'anthropic' => $this->anthropicModels($request->withHeaders([
                    'x-api-key' => $apiKey,
                    'anthropic-version' => '2023-06-01',
                ])->get($url, ['limit' => 1000])->throw()->json()),
            };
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
    private function openAiModels(mixed $body): array
    {
        // The list mixes text models with speech, image and embedding ones and does not tell them apart.
        $textModels = array_filter(
            array_column($body['data'] ?? [], 'id'),
            static fn (string $id): bool => preg_match('/^gpt-\d/', $id) === 1
                && preg_match('/audio|image|realtime|transcribe|tts|search|codex|instruct/', $id) === 0,
        );

        return array_values(array_map(static fn (string $id): array => ['id' => $id, 'name' => $id], $textModels));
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

        // A limit the owner of the key set in the console of the provider reads like an empty account to the SDK.
        $said = mb_strtolower((string) $response?->json('error.message').' '.(string) $response?->json('error.type'));
        $spendLimit = str_contains($said, 'api usage limits') || str_contains($said, 'spend_limit');

        return match (true) {
            $spendLimit => new AiCallFailed(AiFailure::ProviderSpendLimit, $status),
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
