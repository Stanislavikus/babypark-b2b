<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Words that tell, beside a number on a page, that it measures something else than the field. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_definitions', function (Blueprint $table): void {
            $table->json('other_measures')->nullable()->after('is_safety');
        });
    }

    public function down(): void
    {
        Schema::table('field_definitions', function (Blueprint $table): void {
            $table->dropColumn('other_measures');
        });
    }
};
