<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('external_record_links', function (Blueprint $table): void {
            $table->string('remote_catalog_presence', 64)->nullable()->after('external_record_discriminator');
        });
    }

    public function down(): void
    {
        Schema::table('external_record_links', function (Blueprint $table): void {
            $table->dropColumn('remote_catalog_presence');
        });
    }
};
