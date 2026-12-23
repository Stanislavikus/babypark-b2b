<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_platform_owner')->default(false);
        });

        // Whoever could manage the platform until now keeps the access; new administrators no longer get it.
        DB::table('users')
            ->whereIn('role', ['admin', 'programmer'])
            ->where('is_active', true)
            ->update(['is_platform_owner' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('is_platform_owner');
        });
    }
};
