<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L-1b-1: provenance of localized Product core text (docs/03-DOMAIN_MODEL.md →
 * "Multilingual product content" §4). The table stores NO text values: only where a
 * value came from, which source text it was derived from (hash) and who confirmed it.
 *
 * `field` is a plain string (name | description | meta_title | meta_description) on this
 * slice; `field_binding_id` is added when slice L-1c re-points the FieldBindings.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_localized_value_provenance')) {
            return;
        }

        Schema::create('product_localized_value_provenance', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('field', 32);
            $table->string('locale', 8);
            $table->string('origin', 24);
            $table->string('source_locale', 8)->nullable();
            $table->char('source_hash', 64)->nullable();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            // No FK on purpose: the AI suggestion table does not exist yet (doc §4).
            $table->string('ai_suggestion_id', 64)->nullable();
            $table->timestamps();

            $table->unique(
                ['workspace_id', 'product_id', 'field', 'locale'],
                'plvp_ws_product_field_locale_unique',
            );
            $table->index(['workspace_id', 'origin'], 'plvp_ws_origin_index');
        });

        Schema::table('product_localized_value_provenance', function (Blueprint $table): void {
            $table->foreign(
                ['workspace_id', 'product_id'],
                'plvp_ws_product_fk',
            )->references(['workspace_id', 'id'])->on('products')->cascadeOnUpdate()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // The composite foreign keys live on this (child) table, so dropping the table drops them.
        Schema::dropIfExists('product_localized_value_provenance');
    }
};
