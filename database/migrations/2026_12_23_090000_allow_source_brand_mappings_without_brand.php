<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A row without a Brand is the merchant's decision that the source value is not a brand. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('source_brand_mappings', function (Blueprint $table): void {
            $table->uuid('brand_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('source_brand_mappings')->whereNull('brand_id')->delete();

        Schema::table('source_brand_mappings', function (Blueprint $table): void {
            $table->uuid('brand_id')->nullable(false)->change();
        });
    }
};
