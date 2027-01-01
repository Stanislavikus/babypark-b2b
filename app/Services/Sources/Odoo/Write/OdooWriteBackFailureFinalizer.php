<?php

namespace App\Services\Sources\Odoo\Write;

use App\Enums\SourceWriteOperationStatus;
use App\Models\DataSource;
use App\Models\SourceWriteOperation;
use App\Services\Sources\Odoo\Exceptions\OdooAuthException;
use App\Services\Sources\Odoo\Exceptions\OdooForbiddenException;
use Illuminate\Support\Carbon;

final class OdooWriteBackFailureFinalizer
{
    public function __construct(
        private readonly OdooWriteFailureClassifier $classifier,
        private readonly OdooWriteAuthDisabler $authDisabler,
    ) {}

    public function finalizeFromThrowable(
        SourceWriteOperation $journal,
        DataSource $dataSource,
        \Throwable $throwable,
        int $attempts,
    ): void {
        if ($throwable instanceof OdooWriteCallException) {
            if (in_array($throwable->failureReason, ['auth', 'forbidden'], true)) {
                $this->authDisabler->disableWrite($dataSource, $throwable->failureReason);
            }

            $this->save(
                $journal,
                SourceWriteOperationStatus::Failed,
                $throwable->failureReason,
                $attempts,
                $throwable->httpStatus,
            );

            return;
        }

        if ($throwable instanceof OdooAuthException || $throwable instanceof OdooForbiddenException) {
            $this->authDisabler->disableWrite(
                $dataSource,
                $throwable instanceof OdooAuthException ? 'auth' : 'forbidden',
            );
        }

        $classified = $this->classifier->classify($throwable);

        $this->save($journal, SourceWriteOperationStatus::Failed, $classified['reason'], $attempts, $classified['http_status']);
    }

    public function save(
        SourceWriteOperation $journal,
        SourceWriteOperationStatus $status,
        ?string $reason = null,
        int $attempts = 1,
        ?int $httpStatus = null,
        ?string $appliedValue = null,
    ): void {
        $journal->fill([
            'status' => $status,
            'reason' => $reason,
            'applied_value' => $appliedValue,
            'http_status' => $httpStatus,
            'attempts' => $attempts,
            'completed_at' => Carbon::now(),
        ]);
        $journal->save();
    }
}
