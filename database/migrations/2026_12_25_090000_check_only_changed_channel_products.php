<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a check has read about a product, so that the next one can keep the answer for products that did not change. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_runs', function (Blueprint $table): void {
            $table->boolean('only_changed')->default(false);
        });

        Schema::table('sync_run_items', function (Blueprint $table): void {
            $table->char('input_signature', 40)->nullable();
            $table->char('context_signature', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sync_run_items', function (Blueprint $table): void {
            $table->dropColumn(['input_signature', 'context_signature']);
        });

        Schema::table('sync_runs', function (Blueprint $table): void {
            $table->dropColumn('only_changed');
        });
    }
};
