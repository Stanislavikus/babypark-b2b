<?php

namespace App\Services\Sync;

use App\Enums\SyncLiveOutcome;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductAppliedStateKnowledge;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductCommandEvidenceReasonClassification;

final class SyncLiveWorklistBreakdownPresenter
{
    /**
     * @param  array<int, array<string, mixed>>|null  $findings
     * @return list<string>
     */
    public function presentGuidanceLines(SyncLiveOutcome $outcome, ?array $findings): array
    {
        if ($findings === null || $findings === []) {
            if ($outcome === SyncLiveOutcome::Synchronized) {
                return [];
            }

            return [$this->fallbackGuidance($outcome)];
        }

        $parsed = $this->parseFindings($findings);
        $lines = [];

        $productLine = $this->productLine($parsed, $outcome);
        if ($productLine !== null) {
            $lines[] = $productLine;
        }

        $priceLine = $this->priceLine($parsed, $outcome);
        if ($priceLine !== null) {
            $lines[] = $priceLine;
        }

        $photoLine = $this->photoLine($parsed);
        if ($photoLine !== null) {
            $lines[] = $photoLine;
        }

        $categoryLine = $this->categoryLine($parsed);
        if ($categoryLine !== null) {
            $lines[] = $categoryLine;
        }

        foreach ($parsed['language_lines'] as $languageLine) {
            $lines[] = $languageLine;
        }

        $stockLine = $this->stockLine($parsed);
        if ($stockLine !== null) {
            $lines[] = $stockLine;
        }

        if ($lines === []) {
            return [$this->fallbackGuidance($outcome)];
        }

        if ($outcome === SyncLiveOutcome::Ambiguous) {
            return array_merge([__('sync_live.guidance.ambiguous')], $lines);
        }

        return $lines;
    }

    /**
     * @param  array<int, array<string, mixed>>  $findings
     * @return array{
     *     command_entries: list<array{reason: ?string, applied: string, warning_codes: list<string>}>,
     *     media_entries: list<array{reason: string, applied: string}>,
     *     category_reasons: list<string>,
     *     language_lines: list<string>,
     *     direct_reasons: list<string>
     * }
     */
    private function parseFindings(array $findings): array
    {
        $parsed = [
            'command_entries' => [],
            'media_entries' => [],
            'category_reasons' => [],
            'language_lines' => [],
            'direct_reasons' => [],
        ];

        foreach ($findings as $finding) {
            if (! is_array($finding)) {
                continue;
            }

            $code = is_string($finding['code'] ?? null) ? $finding['code'] : '';
            $context = is_array($finding['context'] ?? null) ? $finding['context'] : [];

            if ($code === 'command_evidence') {
                $reason = is_string($context['reason_code'] ?? null) ? $context['reason_code'] : null;
                $applied = is_string($context['applied_state_knowledge'] ?? null)
                    ? $context['applied_state_knowledge']
                    : '';
                $warningCodes = [];
                $rawWarnings = $context['warning_codes'] ?? [];
                if (is_array($rawWarnings)) {
                    foreach ($rawWarnings as $warningCode) {
                        if (is_string($warningCode) && $warningCode !== '') {
                            $warningCodes[] = $warningCode;
                        }
                    }
                }

                $parsed['command_entries'][] = [
                    'reason' => $reason,
                    'applied' => $applied,
                    'warning_codes' => $warningCodes,
                ];

                continue;
            }

            if ($code === 'media_evidence') {
                $reason = is_string($context['reason_code'] ?? null) ? $context['reason_code'] : '';
                $applied = is_string($context['applied_state_knowledge'] ?? null)
                    ? $context['applied_state_knowledge']
                    : '';
                if ($reason !== '' || $applied !== '') {
                    $parsed['media_entries'][] = [
                        'reason' => $reason,
                        'applied' => $applied,
                    ];
                }

                continue;
            }

            if (str_starts_with($code, 'store_view_texts_')) {
                $parsed['language_lines'][] = __('sync_live.breakdown.'.($code === 'store_view_texts_applied' ? 'language.applied' : 'language.not_applied'), [
                    'store' => (string) ($finding['subject'] ?? ''),
                    'locale' => (string) ($context['locale'] ?? ''),
                    'reason' => $this->reasonText($context['reason_code'] ?? null),
                ]);

                continue;
            }

            if (str_starts_with($code, 'category_')) {
                $parsed['category_reasons'][] = $code;

                continue;
            }

            if ($code !== '') {
                $parsed['direct_reasons'][] = $code;
            }
        }

        return $parsed;
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function productLine(array $parsed, SyncLiveOutcome $outcome): ?string
    {
        $productEntries = $this->nonStockCommandEntries($parsed['command_entries'] ?? []);

        if ($productEntries !== []) {
            if ($this->allProductEntriesApplied($productEntries)) {
                return __('sync_live.breakdown.product.applied');
            }

            $failed = $this->firstFailedProductEntry($productEntries);

            if ($failed !== null) {
                $reason = is_string($failed['reason'] ?? null) ? $failed['reason'] : null;

                return __('sync_live.breakdown.product.not_applied', [
                    'reason' => $this->reasonText($reason, $this->attributeDetailFromWarnings($failed['warning_codes'] ?? [])),
                ]);
            }
        }

        foreach ($parsed['direct_reasons'] as $directReason) {
            if (str_starts_with($directReason, 'category_')) {
                continue;
            }

            return __('sync_live.breakdown.product.not_applied', [
                'reason' => $this->reasonText($directReason),
            ]);
        }

        return match ($outcome) {
            SyncLiveOutcome::Synchronized => __('sync_live.breakdown.product.applied'),
            SyncLiveOutcome::Partial => __('sync_live.breakdown.product.partial'),
            SyncLiveOutcome::NotApplied => __('sync_live.breakdown.product.not_applied', [
                'reason' => $this->reasonText(null),
            ]),
            SyncLiveOutcome::Ambiguous => __('sync_live.breakdown.product.ambiguous'),
        };
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function photoLine(array $parsed): ?string
    {
        if ($parsed['media_entries'] === []) {
            return null;
        }

        $failed = false;
        $firstReason = null;

        foreach ($parsed['media_entries'] as $entry) {
            if (($entry['applied'] ?? '') !== AdobeProductAppliedStateKnowledge::KnownApplied->value) {
                $failed = true;
                $firstReason ??= is_string($entry['reason'] ?? null) ? $entry['reason'] : null;
            }
        }

        if (! $failed) {
            return __('sync_live.breakdown.photo.applied');
        }

        return __('sync_live.breakdown.photo.not_applied', [
            'reason' => $this->reasonText($firstReason),
        ]);
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function categoryLine(array $parsed): ?string
    {
        if ($parsed['category_reasons'] === [] && ! $this->hasCategoryMappingDirectReason($parsed['direct_reasons'])) {
            return null;
        }

        if ($parsed['category_reasons'] !== []) {
            return __('sync_live.breakdown.category.not_applied', [
                'reason' => $this->reasonText($parsed['category_reasons'][0]),
            ]);
        }

        return __('sync_live.breakdown.category.not_applied', [
            'reason' => $this->reasonText($parsed['direct_reasons'][0] ?? null),
        ]);
    }

    /**
     * @param  list<string>  $directReasons
     */
    private function hasCategoryMappingDirectReason(array $directReasons): bool
    {
        foreach ($directReasons as $reason) {
            if (in_array($reason, [
                'category_mapping_missing',
                'missing_category_mapping',
                'attribute_set_unconfigured',
            ], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function priceLine(array $parsed, SyncLiveOutcome $outcome): ?string
    {
        foreach ($parsed['direct_reasons'] ?? [] as $directReason) {
            if (in_array($directReason, ['price_unavailable', 'price_configuration_error'], true)) {
                return __('sync_live.breakdown.price.not_applied', [
                    'reason' => $this->reasonText($directReason),
                ]);
            }
        }

        foreach ($parsed['command_entries'] ?? [] as $entry) {
            $reason = is_string($entry['reason'] ?? null) ? $entry['reason'] : null;

            if ($reason !== null && str_contains($reason, 'price')) {
                if ($this->commandEntryIsApplied($entry)) {
                    return __('sync_live.breakdown.price.applied');
                }

                return __('sync_live.breakdown.price.not_applied', [
                    'reason' => $this->reasonText($reason),
                ]);
            }
        }

        if ($outcome === SyncLiveOutcome::Synchronized) {
            return null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function stockLine(array $parsed): ?string
    {
        foreach ($parsed['command_entries'] ?? [] as $entry) {
            $reason = is_string($entry['reason'] ?? null) ? $entry['reason'] : null;

            if ($reason === null || ! AdobeProductCommandEvidenceReasonClassification::isStockReason($reason)) {
                continue;
            }

            if ($this->commandEntryIsApplied($entry)) {
                return __('sync_live.breakdown.stock.applied', [
                    'reason' => $this->reasonText($reason),
                ]);
            }

            return __('sync_live.breakdown.stock.not_applied', [
                'reason' => $this->reasonText($reason),
            ]);
        }

        return null;
    }

    /**
     * @param  list<array{reason: ?string, applied: string, warning_codes: list<string>}>  $entries
     * @return list<array{reason: ?string, applied: string, warning_codes: list<string>}>
     */
    private function nonStockCommandEntries(array $entries): array
    {
        $productEntries = [];

        foreach ($entries as $entry) {
            $reason = is_string($entry['reason'] ?? null) ? $entry['reason'] : null;

            if ($reason !== null && AdobeProductCommandEvidenceReasonClassification::isStockReason($reason)) {
                continue;
            }

            $productEntries[] = $entry;
        }

        return $productEntries;
    }

    /**
     * @param  list<array{reason: ?string, applied: string, warning_codes: list<string>}>  $entries
     */
    private function allProductEntriesApplied(array $entries): bool
    {
        foreach ($entries as $entry) {
            if (! $this->commandEntryIsApplied($entry)) {
                return false;
            }
        }

        return $entries !== [];
    }

    /**
     * @param  list<array{reason: ?string, applied: string, warning_codes: list<string>}>  $entries
     * @return array{reason: ?string, applied: string, warning_codes: list<string>}|null
     */
    private function firstFailedProductEntry(array $entries): ?array
    {
        $ambiguous = null;
        $notApplied = null;

        foreach ($entries as $entry) {
            if ($this->commandEntryIsApplied($entry)) {
                continue;
            }

            if (($entry['applied'] ?? '') === AdobeProductAppliedStateKnowledge::UnknownOrAmbiguous->value) {
                $ambiguous ??= $entry;

                continue;
            }

            $notApplied ??= $entry;
        }

        return $ambiguous ?? $notApplied;
    }

    /**
     * @param  array{reason: ?string, applied: string, warning_codes?: list<string>}  $entry
     */
    private function commandEntryIsApplied(array $entry): bool
    {
        $applied = $entry['applied'] ?? '';

        if ($applied !== '') {
            return $applied === AdobeProductAppliedStateKnowledge::KnownApplied->value;
        }

        $reason = is_string($entry['reason'] ?? null) ? $entry['reason'] : null;

        return $reason !== null
            && AdobeProductCommandEvidenceReasonClassification::isProductStepSuccessReason($reason);
    }

    /**
     * @param  list<string>  $warningCodes
     */
    private function attributeDetailFromWarnings(array $warningCodes): ?string
    {
        $labels = [];

        foreach ($warningCodes as $warningCode) {
            if (! str_starts_with($warningCode, 'attribute:')) {
                continue;
            }

            $code = substr($warningCode, strlen('attribute:'));
            if ($code !== '') {
                $labels[] = $code;
            }
        }

        if ($labels === []) {
            return null;
        }

        return implode(', ', $labels);
    }

    private function reasonText(?string $reasonCode, ?string $attributeDetail = null): string
    {
        if ($reasonCode === null || $reasonCode === '') {
            return __('sync_live.breakdown.reason.unknown');
        }

        $key = 'sync_live.breakdown.reason.'.$reasonCode;
        $translated = __($key);

        if ($translated !== $key) {
            if ($attributeDetail !== null && $attributeDetail !== '') {
                return __('sync_live.breakdown.reason.with_attributes', [
                    'message' => $translated,
                    'attributes' => $attributeDetail,
                ]);
            }

            return $translated;
        }

        return __('sync_live.breakdown.reason.unknown');
    }

    private function fallbackGuidance(SyncLiveOutcome $outcome): string
    {
        return match ($outcome) {
            SyncLiveOutcome::NotApplied => __('sync_live.guidance.not_applied'),
            SyncLiveOutcome::Partial => __('sync_live.guidance.partial'),
            SyncLiveOutcome::Ambiguous => __('sync_live.guidance.ambiguous'),
            SyncLiveOutcome::Synchronized => '',
        };
    }
}
