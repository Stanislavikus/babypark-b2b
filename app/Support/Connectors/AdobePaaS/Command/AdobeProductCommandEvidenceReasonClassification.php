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
        'configurable_child_link_reconciled',
        'configurable_option_no_op',
        'configurable_option_post_reconciled_pre_link',
        'configurable_option_put_reconciled',
        'stock_state_already_matches',
        'stock_write_verified',
    ];

    public static function isProductStepSuccessReason(string $reason): bool
    {
        return in_array($reason, self::PRODUCT_STEP_SUCCESS_REASONS, true);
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
