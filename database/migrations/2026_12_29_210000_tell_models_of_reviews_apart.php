<?php

use App\Models\Workspace;
use App\Services\Ai\BuyerVoice\BuyerVoiceCollector;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A model of reviews is now told apart by its type of goods and by every unexplained word of the name, not by the short field
 * alone. Reviews paid for earlier stay with their products. Where different goods shared one model nobody knows whose reviews
 * they are, so nobody takes them over.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('buyer_voice_questions')->whereNotNull('model_key')->distinct()->pluck('workspace_id') as $id) {
            $workspace = Workspace::query()->find($id);
            $rows = DB::table('buyer_voice_questions')->where('workspace_id', $id)->whereNotNull('model_key');
            if ($workspace === null) {
                continue;
            }
            $products = app(BuyerVoiceCollector::class)->models($workspace, PHP_INT_MAX, (clone $rows)->pluck('product_id')->map(intval(...))->all())['products'];
            foreach ((clone $rows)->get(['product_id', 'model_key'])->groupBy('model_key') as $old => $cards) {
                $new = $cards->map(static fn (object $card): ?string => $products[(int) $card->product_id] ?? null)->filter()->unique()->values();
                if ($new->count() === 1 && $new[0] !== (string) $old) {
                    foreach (['buyer_voice_lookups', 'buyer_voice_insights', 'buyer_voice_decisions', 'buyer_voice_questions'] as $table) {
                        DB::table($table)->where('workspace_id', $id)->where('model_key', (string) $old)->update(['model_key' => $new[0]]);
                    }
                } elseif ($new->count() > 1) {
                    foreach ($cards as $card) {
                        DB::table('buyer_voice_questions')->where('workspace_id', $id)->where('product_id', $card->product_id)
                            ->update(['model_key' => $products[(int) $card->product_id] ?? null]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        // The short keys are read from the cards again by the earlier code.
    }
};
