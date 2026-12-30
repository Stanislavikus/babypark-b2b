<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Titles of a search are kept, so a new word in the dictionary is applied to them without paying again. Runs before saved reviews are settled. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buyer_voice_lookups', function (Blueprint $table): void {
            // Text and not JSON: it is searched for the number of a product.
            $table->mediumText('offers')->nullable()->after('found_reviews');
        });
    }

    public function down(): void
    {
        Schema::table('buyer_voice_lookups', function (Blueprint $table): void {
            $table->dropColumn('offers');
        });
    }
};
