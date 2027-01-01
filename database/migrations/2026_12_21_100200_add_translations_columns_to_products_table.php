<?php

use App\Services\Localization\ProductTranslationsBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L-1b-1: JSON translation columns for Product core text
 * (docs/03-DOMAIN_MODEL.md → "Multilingual product content" §2, §3, §12).
 *
 * The scalar columns products.name / description / meta_title / meta_description are NOT changed:
 * they stay the primary-locale projection and the source for channel export.
 *
 * Columns are created nullable, then backfilled (every non-empty scalar is copied into
 * <field>_translations[<primary locale>] with provenance `legacy_backfill`; NULL becomes `{}`).
 * The backfill needs workspaces.content_primary_locale and product_localized_value_provenance,
 * which the two earlier migrations of this slice create.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'name_translations',
        'description_translations',
        'meta_title_translations',
        'meta_description_translations',
    ];

    public function up(): void
    {
        $missing = array_values(array_filter(
            self::COLUMNS,
            static fn (string $column): bool => ! Schema::hasColumn('products', $column),
        ));

        if ($missing !== []) {
            Schema::table('products', function (Blueprint $table) use ($missing): void {
                foreach ($missing as $column) {
                    $table->json($column)->nullable();
                }
            });
        }

        app(ProductTranslationsBackfill::class)->run();
    }

    public function down(): void
    {
        // Provenance describes the translation values that are about to be dropped:
        // it must not outlive them (up() rebuilds the primary-locale rows as legacy_backfill).
        if (Schema::hasTable('product_localized_value_provenance')) {
            DB::table('product_localized_value_provenance')->delete();
        }

        $existing = array_values(array_filter(
            self::COLUMNS,
            static fn (string $column): bool => Schema::hasColumn('products', $column),
        ));

        if ($existing === []) {
            return;
        }

        Schema::table('products', function (Blueprint $table) use ($existing): void {
            $table->dropColumn($existing);
        });
    }
};
