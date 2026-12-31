<?php

namespace App\Services\Ai;

use App\Enums\AiFailure;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Sends requests to search data services without budget control. `send()` is paid and is used only by the gateway. */
final class DataTransport
{
    /**
     * @param  array<string, string>  $credentials
     * @return array{data: array<string, mixed>, cost: ?string} the cost named by the service, null when it names none
     *
     * @throws AiCallFailed
     */
    public function send(DataEndpoint $endpoint, #[\SensitiveParameter] array $credentials, array $body): array
    {
        $data = $this->answer($endpoint, $credentials, static fn (PendingRequest $request): Response => $request->post($endpoint->url(), $body), true);
        $cost = $endpoint->driver() === 'serper'
            ? (is_numeric($data['credits'] ?? null) ? $endpoint->cost((int) $data['credits']) : null)
            : (is_numeric($data['cost'] ?? null) ? number_format((float) $data['cost'], 6, '.', '') : null);

        return ['data' => $data, 'cost' => $cost];
    }

    /**
     * Reads a prepared answer. Free of charge, so it needs no reservation.
     *
     * @param  array<string, string>  $credentials
     * @return array<string, mixed>
     *
     * @throws AiCallFailed
     */
    public function result(DataEndpoint $endpoint, #[\SensitiveParameter] array $credentials, string $taskId): array
    {
        return $this->answer($endpoint, $credentials, static fn (PendingRequest $request): Response => $request->get($endpoint->resultUrl($taskId)), false);
    }

    /**
     * @param  Closure(PendingRequest): Response  $send
     * @return array<string, mixed>
     */
    private function answer(DataEndpoint $endpoint, #[\SensitiveParameter] array $credentials, Closure $send, bool $isPaid): array
    {
        $request = Http::timeout((int) config('ai_gateway.timeouts.request'))->acceptJson()->asJson();
        $request = $endpoint->driver() === 'serper'
            ? $request->withHeaders(['X-API-KEY' => $credentials['api_key'] ?? ''])
            : $request->withBasicAuth($credentials['login'] ?? '', $credentials['password'] ?? '');

        try {
            $response = $send($request);
        } catch (ConnectionException) {
            throw new AiCallFailed(AiFailure::Network, mayHaveBeenCharged: $isPaid);
        }

        $data = $response->json();
        // DataForSEO reports most errors in the body, with HTTP 200.
        $code = $endpoint->driver() === 'serper' ? 20000 : (int) ($data['status_code'] ?? 0);

        if (! $response->successful() || $code !== 20000) {
            $reason = match (true) {
                $response->status() === 403 => AiFailure::InvalidKey,
                // Serper answers 400 with these words when the paid searches are used up.
                $endpoint->driver() === 'serper' && str_contains(strtolower((string) ($data['message'] ?? '')), 'not enough credits') => AiFailure::NoCredits,
                default => DataServiceCheck::failure($code, $response->status()),
            };

            throw new AiCallFailed($reason, $response->status());
        }
        if (! is_array($data)) {
            throw new AiCallFailed(AiFailure::InvalidOutput, $response->status(), $isPaid);
        }

        return $data;
    }
}
