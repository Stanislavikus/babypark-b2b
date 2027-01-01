<?php

namespace App\Services\Localization;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L-1b-1 backfill (docs/03-DOMAIN_MODEL.md → "Multilingual product content" §12):
 * every non-empty scalar `products.name|description|meta_title|meta_description` is copied into
 * `<field>_translations[<primary content locale of the product's workspace>]` and gets a
 * provenance row with origin `legacy_backfill`.
 *
 * Deliberately built on the query builder only (no Eloquent models, no model events): the
 * projection columns are never touched, so everything that reads them (channel export, Preview)
 * sees byte-identical data before and after.
 *
 * Idempotent and safe to re-run: a field is only filled while its translation object is NULL or
 * empty, so a re-run never overwrites values written later (and never copies a projection that
 * was computed from another locale into the primary locale). After the run no translation
 * column is NULL any more (empty objects are `{}`).
 */
final class ProductTranslationsBackfill
{
    public function __construct(private readonly int $chunkSize = 500) {}

    /**
     * @return array{products_scanned:int, products_updated:int, values_copied:int, provenance_created:int, skipped_without_primary_locale:int, null_columns_normalized:int}
     */
    public function run(?string $workspaceId = null): array
    {
        $stats = [
            'products_scanned' => 0,
            'products_updated' => 0,
            'values_copied' => 0,
            'provenance_created' => 0,
            'skipped_without_primary_locale' => 0,
            'null_columns_normalized' => 0,
        ];

        $supported = array_values(array_map('strval', (array) config('content_locales.locales', [])));
        $primaries = DB::table('workspaces')->pluck('content_primary_locale', 'id')->all();
        $now = now();

        // The migration of the first fields also runs this, before the columns of later fields exist.
        $fields = array_values(array_filter(
            LocalizedProductField::cases(),
            static fn (LocalizedProductField $field): bool => Schema::hasColumn('products', $field->translationsColumn()),
        ));
        $columns = ['id', 'workspace_id'];
        foreach ($fields as $field) {
            $columns[] = $field->projectionColumn();
            $columns[] = $field->translationsColumn();
        }

        DB::table('products')
            ->when($workspaceId !== null, static fn ($query) => $query->where('workspace_id', $workspaceId))
            ->select('id')
            ->chunkById($this->chunkSize, function ($products) use (&$stats, $fields, $columns, $supported, $primaries, $now): void {
                foreach ($products as $product) {
                    foreach ($this->fill((int) $product->id, $fields, $columns, $supported, $primaries, $now) as $key => $count) {
                        $stats[$key] += $count;
                    }
                }
            }, 'id');

        return $stats;
    }

    /**
     * One product under the row lock ProductLocalizedValueWriter takes, so a translation saved while the backfill runs
     * is seen here and stays.
     *
     * @param  list<LocalizedProductField>  $fields
     * @param  list<string>  $columns
     * @param  list<string>  $supported
     * @param  array<string, ?string>  $primaries
     * @return array<string, int>
     */
    private function fill(int $productId, array $fields, array $columns, array $supported, array $primaries, CarbonInterface $now): array
    {
        return DB::transaction(function () use ($productId, $fields, $columns, $supported, $primaries, $now): array {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first($columns);

            if ($product === null) {
                return [];
            }

            $primary = $product->workspace_id !== null ? ($primaries[$product->workspace_id] ?? null) : null;
            $primaryUsable = is_string($primary) && in_array($primary, $supported, true);
            $stats = ['products_scanned' => 1, 'values_copied' => 0, 'null_columns_normalized' => 0];
            $update = $provenanceRows = [];

            foreach ($fields as $field) {
                $translationsColumn = $field->translationsColumn();
                $scalar = $product->{$field->projectionColumn()};
                $canFill = $primaryUsable
                    && $this->decode($product->{$translationsColumn}) === []
                    && is_string($scalar)
                    && trim($scalar) !== '';

                if ($canFill) {
                    $update[$translationsColumn] = json_encode([$primary => $scalar], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    $stats['values_copied']++;
                    $provenanceRows[] = [
                        'workspace_id' => $product->workspace_id,
                        'product_id' => $product->id,
                        'field' => $field->value,
                        'locale' => $primary,
                        'origin' => LocalizedValueOrigin::LegacyBackfill->value,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                } elseif ($product->{$translationsColumn} === null) {
                    $update[$translationsColumn] = '{}';
                    $stats['null_columns_normalized']++;
                }
            }

            if ($update !== []) {
                DB::table('products')->where('id', $product->id)->update($update);
            }

            return [
                ...$stats,
                'products_updated' => $update === [] ? 0 : 1,
                'skipped_without_primary_locale' => $primaryUsable ? 0 : 1,
                'provenance_created' => $provenanceRows === []
                    ? 0
                    : DB::table('product_localized_value_provenance')->insertOrIgnore($provenanceRows),
            ];
        }, 5);
    }

    /** @return array<string, mixed> */
    private function decode(mixed $raw): array
    {
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
