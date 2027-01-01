<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L-1a: workspace content locales (docs/03-DOMAIN_MODEL.md → "Multilingual product content" §1).
 *
 * - content_primary_locale: NOT NULL, default 'uk'.
 * - content_locales: ordered JSON list that always contains the primary locale.
 *   The column stays nullable at the database level on purpose: MySQL does not
 *   accept a literal default on JSON columns and SQLite does not accept an
 *   expression default on ADD COLUMN. The application (Workspace model hook,
 *   ContentLocaleResolver) guarantees a non-null list; the backfill below fills
 *   every existing row.
 * - The supported language set lives in config/content_locales.php, not here.
 */
return new class extends Migration
{
    /** Spec: every existing workspace gets primary "uk" and all four locales. */
    private const BACKFILL_PRIMARY = 'uk';

    private const BACKFILL_LOCALES = ['uk', 'ru', 'en', 'de'];

    public function up(): void
    {
        if (! Schema::hasColumn('workspaces', 'content_primary_locale')) {
            Schema::table('workspaces', function (Blueprint $table): void {
                $table->string('content_primary_locale', 8)->default(self::BACKFILL_PRIMARY);
            });
        }

        if (! Schema::hasColumn('workspaces', 'content_locales')) {
            Schema::table('workspaces', function (Blueprint $table): void {
                $table->json('content_locales')->nullable();
            });
        }

        DB::table('workspaces')
            ->whereNull('content_locales')
            ->update(['content_locales' => json_encode(self::BACKFILL_LOCALES)]);
    }

    public function down(): void
    {
        $columns = array_values(array_filter(
            ['content_primary_locale', 'content_locales'],
            static fn (string $column): bool => Schema::hasColumn('workspaces', $column),
        ));

        if ($columns === []) {
            return;
        }

        Schema::table('workspaces', function (Blueprint $table) use ($columns): void {
            $table->dropColumn($columns);
        });
    }
};
