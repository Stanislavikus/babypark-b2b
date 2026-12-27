<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Two optional texts for buyers: the summary of reviews and the questions with answers, each in the languages of the shop. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->longText('buyer_summary')->nullable();
            $table->longText('faq')->nullable();
            $table->json('buyer_summary_translations')->nullable();
            $table->json('faq_translations')->nullable();
        });
        Schema::table('buyer_voice_questions', function (Blueprint $table): void {
            $table->foreignId('started_by')->nullable()->after('is_waiting')->constrained('users')->nullOnDelete();
            // Texts a person has emptied: the next analysis does not write them again.
            $table->json('emptied')->nullable()->after('started_by');
        });
    }

    public function down(): void
    {
        Schema::table('buyer_voice_questions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('started_by');
            $table->dropColumn('emptied');
        });
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['buyer_summary', 'faq', 'buyer_summary_translations', 'faq_translations']);
        });
    }
};
