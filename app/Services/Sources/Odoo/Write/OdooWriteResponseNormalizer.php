<?php

namespace App\Services\Sources\Odoo\Write;

final class OdooWriteResponseNormalizer
{
    /**
     * @param  array<int|string, mixed>  $decoded
     */
    public function normalize(string $method, array $decoded): OdooWriteNormalizeResult
    {
        if ($method === 'bp_saas_set_name') {
            return $this->normalizeName($decoded);
        }

        if ($method === 'bp_saas_set_status') {
            return $this->normalizeStatus($decoded);
        }

        return new OdooWriteNormalizeResult(OdooWriteNormalizedOutcome::FailedProtocol);
    }

    /**
     * @param  array<int|string, mixed>  $decoded
     */
    private function normalizeName(array $decoded): OdooWriteNormalizeResult
    {
        $row = $this->extractRow($decoded);

        if ($row === null) {
            if ($this->isEmptyOkList($decoded)) {
                return new OdooWriteNormalizeResult(OdooWriteNormalizedOutcome::Unchanged);
            }

            return new OdooWriteNormalizeResult(OdooWriteNormalizedOutcome::FailedProtocol);
        }

        return $this->normalizeStatusRow($row);
    }

    /**
     * @param  array<int|string, mixed>  $decoded
     */
    private function normalizeStatus(array $decoded): OdooWriteNormalizeResult
    {
        $row = $this->extractRow($decoded);

        if ($row === null) {
            if ($this->isEmptyOkList($decoded)) {
                return new OdooWriteNormalizeResult(OdooWriteNormalizedOutcome::Unchanged);
            }

            return new OdooWriteNormalizeResult(OdooWriteNormalizedOutcome::FailedProtocol);
        }

        return $this->normalizeStatusRow($row);
    }

    /**
     * @param  array<int|string, mixed>  $decoded
     */
    private function extractRow(array $decoded): ?array
    {
        if (isset($decoded['result']) && is_array($decoded['result'])) {
            return $this->normalizeRow($decoded['result']);
        }

        if (array_is_list($decoded) && $decoded !== []) {
            $first = $decoded[0] ?? null;

            return is_array($first) ? $this->normalizeRow($first) : null;
        }

        if (isset($decoded['status']) && is_string($decoded['status'])) {
            return $this->normalizeRow($decoded);
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $decoded
     */
    private function isEmptyOkList(array $decoded): bool
    {
        return $decoded === [] || (array_is_list($decoded) && $decoded === []);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function normalizeRow(array $row): ?array
    {
        if (! isset($row['status']) || ! is_string($row['status'])) {
            return null;
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function normalizeStatusRow(array $row): OdooWriteNormalizeResult
    {
        $status = mb_strtolower(trim((string) $row['status']));
        $reason = isset($row['reason']) && is_string($row['reason']) ? $row['reason'] : null;
        $currentName = isset($row['current_name']) && is_string($row['current_name']) ? $row['current_name'] : null;
        $appliedValue = isset($row['applied_value']) && is_string($row['applied_value'])
            ? $row['applied_value']
            : (isset($row['name']) && is_string($row['name']) ? $row['name'] : null);

        return match ($status) {
            'applied' => new OdooWriteNormalizeResult(
                OdooWriteNormalizedOutcome::Applied,
                $reason,
                $currentName,
                $appliedValue,
            ),
            'unchanged' => new OdooWriteNormalizeResult(
                OdooWriteNormalizedOutcome::Unchanged,
                $reason,
                $currentName,
                $appliedValue,
            ),
            'proposed' => new OdooWriteNormalizeResult(
                OdooWriteNormalizedOutcome::Proposed,
                $this->normalizeProposedReason($reason),
                $currentName,
                $appliedValue,
            ),
            'rejected_stale' => new OdooWriteNormalizeResult(
                OdooWriteNormalizedOutcome::RejectedStale,
                $reason,
                $currentName,
                $appliedValue,
            ),
            'rejected_invalid' => new OdooWriteNormalizeResult(
                OdooWriteNormalizedOutcome::RejectedInvalid,
                $reason,
                $currentName,
                $appliedValue,
            ),
            default => new OdooWriteNormalizeResult(OdooWriteNormalizedOutcome::FailedProtocol),
        };
    }

    private function normalizeProposedReason(?string $reason): ?string
    {
        return match ($reason) {
            'not_in_preparation', 'locked', 'already_applied' => $reason,
            default => $reason,
        };
    }
}
