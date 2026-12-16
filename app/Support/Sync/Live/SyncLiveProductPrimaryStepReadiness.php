<?php

namespace App\Support\Sync\Live;

use App\Enums\SyncLiveOutcome;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductCommandEvidenceReasonClassification;

final class SyncLiveProductPrimaryStepReadiness
{
    public function isApplied(SyncLiveProductExecutionResult $result): bool
    {
        return match ($result->outcome) {
            SyncLiveOutcome::Synchronized => true,
            SyncLiveOutcome::Partial => $this->partialIsMediaOnly($result),
            default => false,
        };
    }

    private function partialIsMediaOnly(SyncLiveProductExecutionResult $result): bool
    {
        foreach ($result->findings as $finding) {
            if ($finding->code === 'media_evidence') {
                continue;
            }

            if ($finding->code === 'command_evidence') {
                $reason = (string) ($finding->context['reason_code'] ?? '');
                if (AdobeProductCommandEvidenceReasonClassification::isProductStepSuccessReason($reason)) {
                    continue;
                }
            }

            return false;
        }

        return true;
    }
}