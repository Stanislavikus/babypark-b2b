<?php

namespace App\Support\Sync\FieldMappingPresentation;

use App\Support\Sync\Exceptions\FieldMappingConflictException;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
use Throwable;

final class FieldMappingSafeMessagePresenter
{
    public function present(Throwable $exception): string
    {
        if ($exception instanceof FieldMappingValidationException && $this->isStaleMappingState($exception)) {
            return __('sync_mappings.errors.stale_state');
        }

        if ($exception instanceof FieldMappingConflictException) {
            if (str_contains($exception->getMessage(), 'duplicates an existing global mapping')) {
                return __('sync_mappings.errors.duplicate_global_mapping');
            }

            if (str_contains($exception->getMessage(), 'is already mapped in this sync configuration')) {
                return __('sync_mappings.errors.conflict');
            }

            if (str_contains($exception->getMessage(), 'would conflict with another binding in the effective mapping set')) {
                return __('sync_mappings.errors.effective_external_key_conflict');
            }

            return __('sync_mappings.errors.conflict');
        }

        if ($exception instanceof FieldMappingValidationException) {
            if (str_contains($exception->getMessage(), 'may only be mapped at global scope')) {
                return __('sync_mappings.errors.global_scope_only');
            }

            if (str_contains($exception->getMessage(), 'is not eligible for this connector configuration')) {
                return __('sync_mappings.errors.attribute_set_not_eligible');
            }

            if (str_contains($exception->getMessage(), 'is no longer active in catalogue structure')) {
                return __('sync_mappings.errors.attribute_set_locked');
            }

            if (str_contains($exception->getMessage(), 'is not a current member of attribute set')) {
                return __('sync_mappings.errors.external_key_not_in_set');
            }

            if (str_contains($exception->getMessage(), 'Invalid field mapping batch action')) {
                return __('sync_mappings.errors.invalid_batch_action');
            }

            return __('sync_mappings.errors.invalid_action');
        }

        return __('sync_mappings.errors.invalid_action');
    }

    public function report(Throwable $exception): void
    {
        report($exception);
    }

    private function isStaleMappingState(FieldMappingValidationException $exception): bool
    {
        return str_starts_with($exception->getMessage(), 'No field mapping identified by');
    }
}
