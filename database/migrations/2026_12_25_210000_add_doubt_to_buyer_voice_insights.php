<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A result knows by which instructions it was made and why it is not for buyers. Older results are made again on request. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('buyer_voice_insights', function (Blueprint $table): void {
            $table->string('version', 32)->nullable()->after('model_key');
            $table->string('doubt', 32)->nullable()->after('shops');
        });
        Schema::table('buyer_voice_insights', function (Blueprint $table): void {
            $table->dropColumn('is_doubtful');
        });
    }

    public function down(): void
    {
        Schema::table('buyer_voice_insights', function (Blueprint $table): void {
            $table->boolean('is_doubtful')->default(false)->after('shops');
        });
        Schema::table('buyer_voice_insights', function (Blueprint $table): void {
            $table->dropColumn(['version', 'doubt']);
        });
    }
};
