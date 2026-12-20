<?php

namespace App\Services\Sources\Odoo;

use App\Models\DataSource;
use App\Services\Sources\Odoo\Exceptions\OdooAuthException;
use App\Services\Sources\Odoo\Exceptions\OdooBadRequestException;
use App\Services\Sources\Odoo\Exceptions\OdooClientException;
use App\Services\Sources\Odoo\Exceptions\OdooForbiddenException;
use App\Services\Sources\Odoo\Exceptions\OdooNotFoundException;
use App\Services\Sources\Odoo\Exceptions\OdooProtocolException;
use App\Services\Sources\Odoo\Exceptions\OdooTransientException;
use App\Services\Sources\Records\SourceCursorStore;
use Illuminate\Database\QueryException;

final class OdooSyncFailureHandler
{
    public function __construct(
        private readonly SourceCursorStore $cursorStore,
    ) {}

    public function failPage(
        DataSource $dataSource,
        string $scope,
        ?string $token,
        OdooClientException $exception,
    ): OdooRunCounters {
        if ($token === null) {
            return $this->countersFor($exception);
        }

        [$code, $message] = $this->failureMeta($exception, $scope);
        $this->cursorStore->fail($dataSource, $scope, $token, $code, $message);

        return $this->countersFor($exception);
    }

    public function failPageFromDatabaseLock(
        DataSource $dataSource,
        string $scope,
        ?string $token,
    ): OdooRunCounters {
        return $this->failPageWithCode(
            $dataSource,
            $scope,
            $token,
            'transient',
            'Database lock contention.',
        );
    }

    public function isDatabaseLockFailure(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? '';
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        if ($sqlState === '40001' || in_array($driverCode, [1205, 1213], true)) {
            return true;
        }

        $previous = $exception->getPrevious();

        if ($previous instanceof \PDOException) {
            $code = (int) $previous->getCode();

            if ($code === 40001 || in_array($code, [1205, 1213], true)) {
                return true;
            }
        }

        $message = $exception->getMessage();

        return str_contains($message, '40001')
            || str_contains($message, '1213')
            || str_contains($message, '1205');
    }

    public function failPageWithCode(
        DataSource $dataSource,
        string $scope,
        ?string $token,
        string $code,
        string $message,
    ): OdooRunCounters {
        if ($token !== null) {
            $this->cursorStore->fail($dataSource, $scope, $token, $code, $message);
        }

        return new OdooRunCounters(
            success: false,
            errorCode: str_starts_with($code, 'forbidden:') ? 'forbidden' : ($code === 'auth_failed' ? 'auth_failed' : ($code === 'transient' ? 'transient' : 'protocol')),
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function failureMeta(OdooClientException $exception, string $scope): array
    {
        return match (true) {
            $exception instanceof OdooAuthException => ['auth_failed', $exception->getMessage()],
            $exception instanceof OdooForbiddenException => ['forbidden:'.$scope, $exception->getMessage()],
            $exception instanceof OdooNotFoundException,
            $exception instanceof OdooBadRequestException => ['protocol', $exception->getMessage()],
            $exception instanceof OdooTransientException => ['transient', $exception->getMessage()],
            $exception instanceof OdooProtocolException => ['protocol', $exception->getMessage()],
            default => ['protocol', $exception->getMessage()],
        };
    }

    private function countersFor(OdooClientException $exception): OdooRunCounters
    {
        $code = match (true) {
            $exception instanceof OdooAuthException => 'auth_failed',
            $exception instanceof OdooForbiddenException => 'forbidden',
            $exception instanceof OdooTransientException => 'transient',
            default => 'protocol',
        };

        return new OdooRunCounters(success: false, errorCode: $code);
    }
}
