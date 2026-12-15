<?php

namespace App\Services\RemoteCatalog\Import;

use App\Enums\RemoteCatalog\RemoteCatalogImportDisposition;
use App\Models\ConnectorAccount;
use App\Models\RemoteCatalogSnapshotItem;
use App\Models\Workspace;
use App\Support\RemoteCatalog\Import\AdobeRemoteCatalogImportLineFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

final class RemoteCatalogImportDispositionCache
{
    public const TTL_SECONDS = 60;

    public const CHUNK_SIZE = 500;

    public function __construct(
        private readonly RemoteCatalogImportClassifier $classifier,
        private readonly AdobeRemoteCatalogImportLineFactory $lineFactory,
    ) {}

    public static function generationCacheKey(Workspace $workspace, ConnectorAccount $account): string
    {
        return 'remote-catalog-import:generation:'.$workspace->id.':'.$account->id;
    }

    public static function dispositionGeneration(Workspace $workspace, ConnectorAccount $account): string
    {
        $generation = Cache::get(self::generationCacheKey($workspace, $account));

        if (! is_string($generation) && ! is_numeric($generation)) {
            return '0';
        }

        $stringGeneration = (string) $generation;

        return $stringGeneration === '' ? '0' : $stringGeneration;
    }

    public static function cacheKey(
        Workspace $workspace,
        ConnectorAccount $account,
        ?string $snapshotId,
        string $fingerprint,
    ): string {
        return 'remote-catalog-import:dispositions:'
            .$workspace->id.':'
            .$account->id.':'
            .self::dispositionGeneration($workspace, $account).':'
            .($snapshotId ?? 'none').':'
            .$fingerprint;
    }

    /**
     * @return array{map: array<string, RemoteCatalogImportDisposition>, creatable_count: int}
     */
    public function resolve(
        Workspace $workspace,
        ?string $snapshotId,
        string $cacheKey,
        Builder $filteredQuery,
    ): array {
        $cached = Cache::get($cacheKey);

        if (is_array($cached) && isset($cached['map'], $cached['creatable_count'])) {
            return [
                'map' => $this->hydrateMap($cached['map']),
                'creatable_count' => (int) $cached['creatable_count'],
            ];
        }

        $skus = [];
        $filteredQuery->clone()
            ->select(['remote_catalog_snapshot_items.sku'])
            ->orderBy('remote_catalog_snapshot_items.id')
            ->chunk(self::CHUNK_SIZE, function ($rows) use (&$skus): void {
                foreach ($rows as $row) {
                    $sku = trim((string) ($row->sku ?? ''));
                    if ($sku !== '') {
                        $skus[] = $sku;
                    }
                }
            });

        $skuIndex = RemoteCatalogImportSkuIndex::build($workspace, array_values(array_unique($skus)));

        $map = [];
        $creatableCount = 0;

        $filteredQuery->clone()
            ->orderBy('remote_catalog_snapshot_items.id')
            ->chunk(self::CHUNK_SIZE, function ($items) use ($skuIndex, &$map, &$creatableCount): void {
                foreach ($items as $item) {
                    if (! $item instanceof RemoteCatalogSnapshotItem) {
                        continue;
                    }

                    $line = $this->lineFactory->fromSnapshotItem($item);
                    $disposition = $this->classifier->classify(
                        $line,
                        (bool) $item->getAttribute('is_linked'),
                        $skuIndex,
                    );
                    $map[(string) $item->id] = $disposition;
                    if ($disposition === RemoteCatalogImportDisposition::Creatable) {
                        $creatableCount++;
                    }
                }
            });

        $payload = [
            'map' => array_map(static fn (RemoteCatalogImportDisposition $d): string => $d->value, $map),
            'creatable_count' => $creatableCount,
        ];

        Cache::put($cacheKey, $payload, now()->addSeconds(self::TTL_SECONDS));

        return [
            'map' => $map,
            'creatable_count' => $creatableCount,
        ];
    }

    /**
     * @param  array<string, string>  $raw
     * @return array<string, RemoteCatalogImportDisposition>
     */
    private function hydrateMap(array $raw): array
    {
        $map = [];
        foreach ($raw as $id => $value) {
            $map[$id] = RemoteCatalogImportDisposition::from((string) $value);
        }

        return $map;
    }
}
