<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The unit of a number and how far two sources may differ belong to the field. Existing fields: no unit chosen, no tolerance. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_definitions', function (Blueprint $table): void {
            // An id of App\Support\Fields\MeasureUnits. Empty: the unit named in the label, if there is one.
            $table->string('unit', 40)->nullable()->after('validation_rules');
            $table->decimal('tolerance_percent', 5, 2)->default(0)->after('unit');
            $table->boolean('is_safety')->default(false)->after('tolerance_percent');
        });
    }

    public function down(): void
    {
        Schema::table('field_definitions', function (Blueprint $table): void {
            $table->dropColumn(['unit', 'tolerance_percent', 'is_safety']);
        });
    }
};
