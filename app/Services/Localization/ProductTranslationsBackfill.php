<?php

namespace App\Services\Localization;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use Illuminate\Support\Facades\DB;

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

        $columns = ['id', 'workspace_id'];
        foreach (LocalizedProductField::cases() as $field) {
            $columns[] = $field->projectionColumn();
            $columns[] = $field->translationsColumn();
        }

        DB::table('products')
            ->when($workspaceId !== null, static fn ($query) => $query->where('workspace_id', $workspaceId))
            ->select($columns)
            ->orderBy('id')
            ->chunkById($this->chunkSize, function ($products) use (&$stats, $supported, $primaries, $now): void {
                $provenanceRows = [];

                foreach ($products as $product) {
                    $stats['products_scanned']++;

                    $primary = $product->workspace_id !== null ? ($primaries[$product->workspace_id] ?? null) : null;
                    $primaryUsable = is_string($primary) && in_array($primary, $supported, true);
                    if (! $primaryUsable) {
                        $stats['skipped_without_primary_locale']++;
                    }

                    $update = [];

                    foreach (LocalizedProductField::cases() as $field) {
                        $translationsColumn = $field->translationsColumn();
                        $existing = $this->decode($product->{$translationsColumn});
                        $scalar = $product->{$field->projectionColumn()};
                        $canFill = $primaryUsable
                            && $existing === []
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

                            continue;
                        }

                        if ($product->{$translationsColumn} === null) {
                            $update[$translationsColumn] = '{}';
                            $stats['null_columns_normalized']++;
                        }
                    }

                    if ($update !== []) {
                        DB::table('products')->where('id', $product->id)->update($update);
                        $stats['products_updated']++;
                    }
                }

                if ($provenanceRows !== []) {
                    $stats['provenance_created'] += DB::table('product_localized_value_provenance')
                        ->insertOrIgnore($provenanceRows);
                }
            }, 'id');

        return $stats;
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
