<?php

use App\Models\Workspace;
use App\Services\Ai\BuyerVoice\SavedReviews;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A model of reviews is now told apart by its type of goods and by every unexplained word of the name, not by the short field
 * alone. Reviews paid for earlier go to the model their title proves; the others are set aside untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $shops = DB::table('buyer_voice_questions')->select('workspace_id')->union(DB::table('buyer_voice_lookups')->select('workspace_id'))
            ->union(DB::table('buyer_voice_insights')->select('workspace_id'))->pluck('workspace_id')->unique();
        foreach (Workspace::query()->whereKey($shops)->get() as $workspace) {
            app(SavedReviews::class)->settle($workspace);
        }
    }

    public function down(): void
    {
        // The short keys are read from the cards again by the earlier code; what is set aside stays aside.
    }
};
