<?php

namespace App\Services\Ai;

use App\Enums\AiFailure;
use App\Enums\AiUsageOutcome;
use App\Models\AiConnection;
use App\Models\AiUsageEntry;

final class BudgetedAiGateway implements AiGateway
{
    public function __construct(
        private readonly AiBudgetGuard $budget,
        private readonly AiTransport $transport,
        private readonly DataTransport $dataTransport,
    ) {}

    public function run(AiCall $call): AiResult
    {
        $connection = AiConnection::usableBy($call->workspaceId)->findOrFail($call->model->ai_connection_id);

        [$entry, $pricedModel] = $this->budget->reserve($call, $connection);
        $startedAt = hrtime(true);

        try {
            $response = $this->transport->send(
                $call,
                $connection->driver,
                (string) ($connection->credentials['api_key'] ?? ''),
                'connection-'.$connection->id,
            );
        } catch (AiCallFailed $failure) {
            throw $this->failed($entry, $startedAt, $failure);
        }

        $searches = (int) ($response['web_searches'] ?? 0);
        $cost = bcadd(
            AiCost::of($pricedModel, $response['input_tokens'], $response['output_tokens']),
            (string) AiCost::ofWebSearches($connection->driver, $searches),
            6,
        );
        $valid = $response['data'] !== null;

        $this->close($entry, $startedAt, [
            'outcome' => $valid ? AiUsageOutcome::Ok : AiUsageOutcome::InvalidOutput,
            'failure' => $valid ? null : AiFailure::InvalidOutput,
            'http_status' => 200,
            'input_tokens' => $response['input_tokens'],
            'output_tokens' => $response['output_tokens'],
            'thinking_tokens' => $response['thinking_tokens'],
            'cost_usd' => $cost,
        ]);

        if (! $valid) {
            throw new AiCallFailed(AiFailure::InvalidOutput, 200);
        }

        return new AiResult(
            $response['data'],
            $response['input_tokens'],
            $response['output_tokens'],
            $cost,
            (string) $entry->id,
            $searches,
            $response['pages'] ?? [],
        );
    }

    public function data(DataCall $call): array
    {
        $connection = AiConnection::usableBy($call->workspaceId)->findOrFail($call->connection->id);
        $entry = $this->budget->reserveData($call, $connection);
        $startedAt = hrtime(true);

        try {
            $answer = $this->dataTransport->send($call->endpoint, $connection->credentials, $call->body);
        } catch (AiCallFailed $failure) {
            throw $this->failed($entry, $startedAt, $failure);
        }

        $this->close($entry, $startedAt, [
            'outcome' => AiUsageOutcome::Ok,
            'http_status' => 200,
            // A service that does not name its cost keeps the estimate.
            'cost_usd' => $answer['cost'] ?? $entry->cost_usd,
        ]);

        return $answer['data'];
    }

    /** An unanswered request may still be billed, so its reserved estimate stays in the ledger. */
    private function failed(AiUsageEntry $entry, int $startedAt, AiCallFailed $failure): AiCallFailed
    {
        $this->close($entry, $startedAt, [
            'outcome' => $failure->mayHaveBeenCharged ? AiUsageOutcome::Timeout : AiUsageOutcome::ProviderError,
            'failure' => $failure->reason,
            'http_status' => $failure->httpStatus,
            ...($failure->mayHaveBeenCharged ? [] : ['cost_usd' => '0']),
        ]);

        return $failure;
    }

    /** @param array<string, mixed> $attributes */
    private function close(AiUsageEntry $entry, int $startedAt, array $attributes): void
    {
        $entry->update([...$attributes, 'duration_ms' => intdiv(hrtime(true) - $startedAt, 1_000_000)]);
    }
}
