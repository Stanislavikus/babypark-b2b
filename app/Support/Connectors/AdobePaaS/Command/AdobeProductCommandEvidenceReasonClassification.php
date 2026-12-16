<?php

namespace App\Support\Connectors\AdobePaaS\Command;

final class AdobeProductCommandEvidenceReasonClassification
{
    /** @var list<string> */
    private const PRODUCT_STEP_SUCCESS_REASONS = [
        'adobe_create_post_reconciled',
        'adobe_create_preflight_ready',
        'configurable_parent_create_post_reconciled',
        'configurable_parent_bootstrap_normalized',
        'configurable_parent_bootstrap_not_required',
        'configurable_child_link_no_op',
        'configurable_option_no_op',
        'stock_state_already_matches',
        'stock_write_verified',
    ];

    public static function isProductStepSuccessReason(string $reason): bool
    {
        if (in_array($reason, self::PRODUCT_STEP_SUCCESS_REASONS, true)) {
            return true;
        }

        return str_ends_with($reason, '_already_matches')
            || str_ends_with($reason, '_reconciled')
            || str_ends_with($reason, '_normalized')
            || str_ends_with($reason, '_verified')
            || str_ends_with($reason, '_no_op');
    }

    public static function isStockReason(string $reason): bool
    {
        return str_starts_with($reason, 'stock_');
    }

    public static function isProductBodyReason(string $reason): bool
    {
        return ! self::isStockReason($reason);
    }
}