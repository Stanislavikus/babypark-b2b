<?php

namespace App\Services\Ai\BuyerVoice;

use App\Models\BuyerVoiceQuestions;
use App\Models\ProductFieldValue;
use App\Models\ProductVariant;
use App\Models\VariantFieldValue;

/** An answer for buyers follows its characteristic: a changed value marks the product, `buyer-voice:refresh` writes the answer again. */
final class BuyerVoiceFactObserver
{
    public function saved(ProductFieldValue|VariantFieldValue $value): void
    {
        $this->mark($value);
    }

    public function deleted(ProductFieldValue|VariantFieldValue $value): void
    {
        $this->mark($value);
    }

    private function mark(ProductFieldValue|VariantFieldValue $value): void
    {
        BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $value->workspace_id)
            ->whereIn('product_id', $value instanceof ProductFieldValue
                ? [$value->product_id]
                : ProductVariant::withoutWorkspaceScope()->select('product_id')->whereKey($value->variant_id))
            ->update(['is_stale' => true]);
    }
}
