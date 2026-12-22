<?php

namespace App\Services\Ai;

/** Sends one request without budget control. Used only by the gateway. */
interface AiTransport
{
    /**
     * @return array{data: ?array<string, mixed>, input_tokens: int, output_tokens: int, thinking_tokens: ?int}
     *
     * @throws AiCallFailed
     */
    public function send(AiCall $call, string $driver, #[\SensitiveParameter] string $apiKey, string $connectionName): array;

    /**
     * @return list<array{id: string, name: string}>
     *
     * @throws AiCallFailed
     */
    public function listModels(string $driver, #[\SensitiveParameter] string $apiKey): array;
}
