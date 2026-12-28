<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Decisions of people about what buyers may see, the check of the trial, and the changes of a person in the questions of
 * one product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('buyer_voice_decisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('process', 16);
            // Empty: a whole topic, for every model now and later.
            $table->string('model_key', 191)->default('');
            $table->string('subject', 120);
            $table->boolean('is_shown');
            // The words of a person in place of ours, by language.
            $table->json('texts')->nullable();
            // Words of the reviews the statement stands on: a new analysis writes the statement in other words.
            $table->json('quotes')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'process', 'model_key', 'subject'], 'buyvoicedec_ws_subject_unique');
        });
        Schema::table('buyer_voice_insights', function (Blueprint $table): void {
            // What a person has found while checking: {total, errors, safety}. Null: not checked.
            $table->json('checked')->nullable()->after('themes');
        });
        Schema::table('buyer_voice_questions', function (Blueprint $table): void {
            $table->json('checked')->nullable()->after('items');
            // {items, own, order, accepted}: what people have changed. The analysis never touches it.
            $table->json('edits')->nullable()->after('checked');
            // A characteristic or a rule has changed since the texts were written.
            $table->boolean('is_stale')->default(false)->after('is_waiting');
            $table->index(['workspace_id', 'is_stale'], 'buyvoiceq_ws_stale_idx');
        });
        // Answers of the trial keep names of characteristics instead of their codes, so they cannot follow the card.
        // The reviews stay: only the short second step is asked again.
        DB::table('buyer_voice_questions')->update(['items' => null, 'facts_hash' => null]);
    }

    public function down(): void
    {
        Schema::table('buyer_voice_questions', function (Blueprint $table): void {
            $table->dropIndex('buyvoiceq_ws_stale_idx');
            $table->dropColumn(['checked', 'edits', 'is_stale']);
        });
        Schema::table('buyer_voice_insights', function (Blueprint $table): void {
            $table->dropColumn('checked');
        });
        Schema::dropIfExists('buyer_voice_decisions');
    }
};
