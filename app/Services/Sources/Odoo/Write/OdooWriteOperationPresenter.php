<?php

namespace App\Services\Sources\Odoo\Write;

use App\Enums\SourceWriteOperationStatus;
use App\Enums\SourceWriteOperationType;
use App\Models\SourceWriteOperation;

final class OdooWriteOperationPresenter
{
    public function operationLabel(SourceWriteOperation $operation): string
    {
        return match ($operation->operation) {
            SourceWriteOperationType::SetName => __('odoo.product.operations.set_name'),
            SourceWriteOperationType::SetStatus => __('odoo.product.operations.set_status'),
        };
    }

    public function statusLabel(SourceWriteOperation $operation): string
    {
        return match ($operation->status) {
            SourceWriteOperationStatus::Pending => __('odoo.product.status.pending'),
            SourceWriteOperationStatus::Applied => __('odoo.product.status.applied'),
            SourceWriteOperationStatus::Unchanged => __('odoo.product.status.unchanged'),
            SourceWriteOperationStatus::Proposed => __('odoo.product.status.proposed'),
            SourceWriteOperationStatus::RejectedStale => __('odoo.product.status.rejected_stale'),
            SourceWriteOperationStatus::RejectedInvalid => __('odoo.product.status.rejected_invalid'),
            SourceWriteOperationStatus::Failed => __('odoo.product.status.failed'),
        };
    }

    public function reasonLabel(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }

        $key = 'odoo.product.reasons.'.$reason;

        return __($key) !== $key ? __($key) : $reason;
    }

    public function resultLabel(OdooWriteBackPushResult $result): string
    {
        if ($result->operation !== null) {
            $reason = $result->operation->status === SourceWriteOperationStatus::Proposed
                ? $this->proposedReasonLabel($result->operation->reason)
                : $this->reasonLabel($result->operation->reason);

            return implode('. ', array_filter([$this->statusLabel($result->operation), $reason]));
        }

        $key = 'odoo.product.skipped.'.$result->skipReason;

        return __($key) !== $key ? __($key) : (string) ($result->skipReason ?? $result->kind);
    }

    public function proposedReasonLabel(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }

        $key = 'odoo.product.proposed.'.$reason;

        return __($key) !== $key ? __($key) : $this->reasonLabel($reason);
    }
}
