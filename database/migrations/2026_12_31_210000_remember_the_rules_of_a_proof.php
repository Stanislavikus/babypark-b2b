<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A value proven under older rules or other settings of its field is a question again; null means that nobody knows the rules. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_characteristics', fn (Blueprint $table) => $table->string('proven_by', 40)->nullable()->after('level'));
    }

    public function down(): void
    {
        Schema::table('product_characteristics', fn (Blueprint $table) => $table->dropColumn('proven_by'));
    }
};
