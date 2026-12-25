<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The search goes step by step, by name and by barcode, and what was collected is analysed: once per model for the
 * reviews, once per product for the questions, because answers come from characteristics of the product.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Left from the trial: questions of Google, none was found, and searches without a result, asked in another order.
        DB::table('buyer_voice_lookups')->where('kind', 'questions')->delete();
        DB::table('buyer_voice_lookups')->where('state', '!=', 'done')->delete();

        Schema::table('buyer_voice_lookups', function (Blueprint $table): void {
            $table->string('search_by', 16)->default('name')->after('kind');
        });
        // The new index comes first: the foreign key of the workspace needs one all the time.
        Schema::table('buyer_voice_lookups', function (Blueprint $table): void {
            $table->unique(['workspace_id', 'model_key', 'country', 'search_by'], 'buyvoice_ws_step_unique');
            $table->index(['workspace_id', 'found_id'], 'buyvoice_ws_found_idx');
        });
        Schema::table('buyer_voice_lookups', function (Blueprint $table): void {
            $table->dropUnique('buyvoice_ws_model_unique');
        });
        Schema::table('buyer_voice_lookups', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });

        Schema::create('buyer_voice_insights', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('model_key', 191);
            $table->unsignedSmallInteger('reviews')->default(0);
            $table->unsignedSmallInteger('shops')->default(0);
            // Nearly all reviews are from one shop and have the highest rating.
            $table->boolean('is_doubtful')->default(false);
            // Null while the paid request has no answer.
            $table->json('themes')->nullable();
            $table->string('failure', 32)->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'model_key'], 'buyvoiceins_ws_model_unique');
        });

        Schema::create('buyer_voice_questions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            // Null when the product has no brand or model to search by.
            $table->string('model_key', 191)->nullable();
            // What the answers were made from, so the same data is never paid for twice.
            $table->char('facts_hash', 64)->nullable();
            $table->json('items')->nullable();
            $table->string('failure', 32)->nullable();
            $table->boolean('is_waiting')->default(false);
            $table->timestamps();

            $table->unique(['workspace_id', 'product_id'], 'buyvoiceq_ws_product_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('buyer_voice_questions');
        Schema::dropIfExists('buyer_voice_insights');

        DB::table('buyer_voice_lookups')->where('search_by', '!=', 'name')->delete();
        Schema::table('buyer_voice_lookups', function (Blueprint $table): void {
            $table->string('kind', 16)->default('reviews');
        });
        Schema::table('buyer_voice_lookups', function (Blueprint $table): void {
            $table->unique(['workspace_id', 'kind', 'country', 'model_key'], 'buyvoice_ws_model_unique');
        });
        Schema::table('buyer_voice_lookups', function (Blueprint $table): void {
            $table->dropUnique('buyvoice_ws_step_unique');
            $table->dropIndex('buyvoice_ws_found_idx');
        });
        Schema::table('buyer_voice_lookups', function (Blueprint $table): void {
            $table->dropColumn('search_by');
        });
    }
};
