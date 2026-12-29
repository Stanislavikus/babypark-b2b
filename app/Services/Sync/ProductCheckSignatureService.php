<?php

namespace App\Services\Sync;

use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\DataSource;
use App\Models\ExternalRecordLink;
use App\Models\MediaAsset;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductChannelText;
use App\Models\ProductFieldValue;
use App\Models\ProductMedia;
use App\Models\ProductVariant;
use App\Models\VariantFieldValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Says whether anything a readiness check reads about a product has changed since the last check (ADR-104).
 * It reads only the number and the last change of the rows of a product, never their values. A deleted row changes the number.
 */
final class ProductCheckSignatureService
{
    private const int CHUNK = 500;

    /**
     * @param  list<int>  $productIds
     * @param  array<string, mixed>  $snapshot  input of the check, see SyncPreviewConfigurationSnapshotBuilder
     * @return array<int, ?string> by product; null = changed a moment ago, another change in the same second would stay unseen
     */
    public function signatures(string $workspaceId, string $connectorAccountId, array $productIds, array $snapshot): array
    {
        $now = now();
        $common = $this->canonical([
            $snapshot['field_mappings'] ?? [],
            $snapshot['connector_execution_configuration'] ?? [],
            $snapshot['external_context'] ?? [],
            $this->facts(PriceList::withoutWorkspaceScope()->where('workspace_id', $workspaceId), 'workspace_id')[$workspaceId] ?? null,
            // The rows of a source change at every reading, only its settings matter here.
            DataSource::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->orderBy('id')->get(['id', 'type', 'settings'])->toArray(),
        ]);
        $classifications = array_column($snapshot['adobe_product_classifications'] ?? [], null, 'product_id');
        $signatures = [];

        foreach (array_chunk($productIds, self::CHUNK) as $chunk) {
            $sources = $this->productFacts($workspaceId, $connectorAccountId, $chunk, $now);

            $channelTexts = $this->facts(ProductChannelText::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
                ->where('connector_account_id', $connectorAccountId)->whereIntegerInRaw('product_id', $chunk), 'product_id');

            foreach ($chunk as $productId) {
                $facts = array_map(static fn (array $source): ?array => $source[$productId] ?? null, $sources);
                // Added only where they exist, so products without own texts keep the result of their last check.
                if (isset($channelTexts[$productId])) {
                    $facts[] = $channelTexts[$productId];
                }
                $lastChange = max(array_map(static fn (?array $fact): string => (string) ($fact['changed'] ?? ''), $facts));
                $signatures[$productId] = $lastChange >= $now->copy()->subSecond()->format('Y-m-d H:i:s')
                    ? null
                    : sha1($common.$this->canonical([$facts, $classifications[(string) $productId] ?? null]));
            }
        }

        return $signatures;
    }

    /**
     * @param  list<int>  $productIds
     * @return list<array<int|string, array{rows: int, changed: ?string, valid?: int}>> one entry per source, by product
     */
    private function productFacts(string $workspaceId, string $connectorAccountId, array $productIds, Carbon $now): array
    {
        $ofProducts = static fn (string $model): Builder => $model::withoutWorkspaceScope()
            ->where((new $model)->getTable().'.workspace_id', $workspaceId)
            ->whereIntegerInRaw((new $model)->getTable().'.product_id', $productIds);
        $ofVariants = static fn (string $model, string $key): Builder => $model::withoutWorkspaceScope()
            ->join('product_variants', 'product_variants.id', '=', (new $model)->getTable().'.'.$key)
            ->where((new $model)->getTable().'.workspace_id', $workspaceId)
            ->whereIntegerInRaw('product_variants.product_id', $productIds);
        $products = static fn (): Builder => Product::withoutWorkspaceScope()
            ->where('products.workspace_id', $workspaceId)
            ->whereIntegerInRaw('products.id', $productIds);

        return [
            $this->facts($products(), 'products.id'),
            $this->facts($products()->join('brands', 'brands.id', '=', 'products.brand_id'), 'products.id', Brand::class),
            $this->facts($products()->join('brand_sources', 'brand_sources.brand_id', '=', 'products.brand_id'), 'products.id', BrandSource::class),
            $this->facts($ofProducts(ProductVariant::class), 'product_variants.product_id'),
            $this->facts($ofProducts(ProductFieldValue::class), (new ProductFieldValue)->getTable().'.product_id'),
            $this->facts($ofVariants(VariantFieldValue::class, 'variant_id'), 'product_variants.product_id'),
            $this->facts($ofProducts(ProductMedia::class), 'product_media.product_id'),
            $this->facts($ofProducts(ProductMedia::class)->join('media_assets', 'media_assets.id', '=', 'product_media.media_asset_id'), 'product_media.product_id', MediaAsset::class),
            // A price starts and ends by the clock, without a change of its row.
            $this->facts($ofVariants(PriceListItem::class, 'product_variant_id'), 'product_variants.product_id', null, $now),
            $this->facts($ofProducts(ExternalRecordLink::class)->where('connector_account_id', $connectorAccountId), 'external_record_links.product_id'),
            $this->facts($ofVariants(ExternalRecordLink::class, 'product_variant_id')->where('connector_account_id', $connectorAccountId), 'product_variants.product_id'),
        ];
    }

    /**
     * @param  ?string  $changedIn  model whose rows are watched, when it is not the one of the query
     * @return array<int|string, array{rows: int, changed: ?string, valid?: int}>
     */
    private function facts(Builder $query, string $groupBy, ?string $changedIn = null, ?Carbon $validAt = null): array
    {
        $table = $changedIn === null ? $query->getModel()->getTable() : (new $changedIn)->getTable();
        $query->selectRaw("{$groupBy} as owner_key, COUNT(*) as row_count, MAX({$table}.updated_at) as changed_at")->groupBy($groupBy);

        if ($validAt !== null) {
            $query->selectRaw(
                "SUM(CASE WHEN ({$table}.valid_from IS NULL OR {$table}.valid_from <= ?) AND ({$table}.valid_until IS NULL OR {$table}.valid_until >= ?) THEN 1 ELSE 0 END) as valid_count",
                [$validAt, $validAt],
            );
        }

        $facts = [];

        foreach ($query->toBase()->get() as $row) {
            $facts[$row->owner_key] = ['rows' => (int) $row->row_count, 'changed' => $row->changed_at]
                + ($validAt === null ? [] : ['valid' => (int) $row->valid_count]);
        }

        return $facts;
    }

    /** MySQL returns the keys of a stored snapshot in its own order. */
    private function canonical(array $value): string
    {
        return json_encode(Arr::sortRecursive($value), JSON_THROW_ON_ERROR);
    }
}
