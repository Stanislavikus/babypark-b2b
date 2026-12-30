<?php

namespace App\Jobs\Connectors;

use App\Enums\ConnectorDiscoveryRunLifecycleErrorCode;
use App\Models\ConnectorAccount;
use App\Services\Connectors\AdobePaaSDiscoveryService;
use App\Services\Connectors\ConnectedAttributeSetsRefresher;
use App\Services\Connectors\ConnectorDiscoveryRunPersistence;
use App\Services\Sync\VerifiedCanonicalFieldMappingMaterializer;
use App\Support\Connectors\ConnectorAccountOperationLock;
use App\Support\Connectors\Exceptions\ConnectorDiscoverySourceInvalidAfterReservationException;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

class ConnectorDiscoveryRunJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public int $maxExceptions = 1;

    public function __construct(
        private readonly string $workspaceId,
        private readonly string $connectorAccountId,
        private readonly string $discoveryRunId,
        private readonly int $retryUntilTimestamp,
    ) {
        $this->onConnection('database_connectors');
        $this->onQueue('connectors');
    }

    public function retryUntil(): DateTimeInterface
    {
        return CarbonImmutable::createFromTimestamp($this->retryUntilTimestamp);
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(ConnectorAccountOperationLock::sharedKey($this->connectorAccountId)))
                ->shared()
                ->releaseAfter(30)
                ->expireAfter(1100),
        ];
    }

    public function handle(
        AdobePaaSDiscoveryService $service,
        ConnectorDiscoveryRunPersistence $persistence,
        ?VerifiedCanonicalFieldMappingMaterializer $mappingMaterializer = null,
    ): void {
        $mappingMaterializer ??= app(VerifiedCanonicalFieldMappingMaterializer::class);

        try {
            $this->handleSafely($service, $persistence, $mappingMaterializer);
        } catch (ConnectorDiscoveryRunJobExecutionException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new ConnectorDiscoveryRunJobExecutionException;
        }
    }

    private function handleSafely(
        AdobePaaSDiscoveryService $service,
        ConnectorDiscoveryRunPersistence $persistence,
        VerifiedCanonicalFieldMappingMaterializer $mappingMaterializer,
    ): void {
        $slot = $persistence->reserveExecutionSlot(
            $this->workspaceId,
            $this->connectorAccountId,
            $this->discoveryRunId,
        );

        if (! $slot['reserved']) {
            if ($slot['releaseDelaySeconds'] !== null) {
                $this->release($slot['releaseDelaySeconds']);
            }

            return;
        }

        $startedAtNs = hrtime(true);

        try {
            $result = $service->execute(
                $this->workspaceId,
                $this->connectorAccountId,
                $this->discoveryRunId,
            );
        } catch (ConnectorDiscoverySourceInvalidAfterReservationException) {
            $persistence->terminalizePreExecutionFailure(
                $this->workspaceId,
                $this->connectorAccountId,
                $this->discoveryRunId,
                ConnectorDiscoveryRunLifecycleErrorCode::SourceInvalidBeforeExecution,
            );

            return;
        } catch (\Throwable) {
            $elapsedNs = hrtime(true) - $startedAtNs;
            $durationMs = (int) ceil($elapsedNs / 1_000_000);

            $persistence->persistAttemptDurationOnly(
                $this->workspaceId,
                $this->connectorAccountId,
                $this->discoveryRunId,
                $durationMs,
            );

            throw new ConnectorDiscoveryRunJobExecutionException;
        }

        $elapsedNs = hrtime(true) - $startedAtNs;
        $durationMs = (int) ceil($elapsedNs / 1_000_000);

        $retryUntilAt = CarbonImmutable::createFromTimestamp($this->retryUntilTimestamp);

        $releaseDelaySeconds = $persistence->finalizeAfterVendorAttempt(
            $this->workspaceId,
            $this->connectorAccountId,
            $this->discoveryRunId,
            $result,
            $durationMs,
            $retryUntilAt,
        );

        if ($releaseDelaySeconds !== null) {
            $this->release($releaseDelaySeconds);

            return;
        }

        if ($result->succeeded) {
            try {
                $mappingMaterializer->materialize($this->workspaceId, $this->connectorAccountId);
            } catch (\Throwable $exception) {
                report($exception);
            }

            try {
                app(ConnectedAttributeSetsRefresher::class)->refresh(ConnectorAccount::withoutWorkspaceScope()
                    ->where('workspace_id', $this->workspaceId)->whereKey($this->connectorAccountId)->firstOrFail());
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }

    public function failed(?\Throwable $exception): void
    {
        app(ConnectorDiscoveryRunPersistence::class)->terminalizeWithStoredVendorClassification(
            $this->workspaceId,
            $this->connectorAccountId,
            $this->discoveryRunId,
        );
    }

    public function workspaceId(): string
    {
        return $this->workspaceId;
    }

    public function connectorAccountId(): string
    {
        return $this->connectorAccountId;
    }

    public function discoveryRunId(): string
    {
        return $this->discoveryRunId;
    }
}
