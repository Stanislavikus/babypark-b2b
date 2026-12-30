<?php

namespace App\Services\Ai\BuyerVoice;

use App\Models\Brand;
use App\Models\BuyerVoiceQuestions;
use App\Models\Product;
use App\Models\SourceRecord;

/** What a card says about its model has changed: `buyer-voice:refresh` looks whether its reviews are still about it. */
final class BuyerVoiceCardObserver
{
    public function updated(Product|Brand|SourceRecord $changed): void
    {
        if (! $changed->wasChanged(['name', 'name_translations', 'brand_id', 'source_snapshot', 'product_id'])) {
            return;
        }
        BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $changed->workspace_id)
            ->whereIn('product_id', match (true) {
                $changed instanceof Product => [$changed->id],
                $changed instanceof Brand => Product::withoutWorkspaceScope()->select('id')->where('brand_id', $changed->id),
                default => array_filter([$changed->product_id, $changed->getPrevious()['product_id'] ?? null]),
            })
            ->update(['is_stale' => true]);
    }
}
