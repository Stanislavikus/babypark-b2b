<?php

namespace Tests\Feature\Connectors;

use App\Models\User;

final class ConnectorConnectionCheckDispatchServiceStub
{
    public int $callCount = 0;

    public ?string $executeManualResult = null;

    public ?\Closure $executeManualCallback = null;

    public ?\Throwable $executeManualThrowable = null;

    public function executeManual(User $actor, string $workspaceId, string $connectorAccountId): string
    {
        $this->callCount++;

        if ($this->executeManualThrowable !== null) {
            throw $this->executeManualThrowable;
        }

        if ($this->executeManualCallback !== null) {
            ($this->executeManualCallback)($actor, $workspaceId, $connectorAccountId);
        }

        if ($this->executeManualResult === null) {
            throw new \RuntimeException('Unexpected executeManual call in test stub.');
        }

        return $this->executeManualResult;
    }
}
