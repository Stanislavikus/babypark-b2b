<?php

namespace Tests\Unit\Sync;

use App\Enums\SyncDataDomain;
use App\Services\Connectors\AdobeRemoteCatalogProjectionService;
use App\Services\Connectors\RemoteCatalogScanService;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportDispositionCache;
use App\Support\Connectors\AdobePaaS\EntityTrust\AdobeConnectorAccountTargetSnapshotResolver;
use App\Support\Connectors\RemoteCatalog\RemoteCatalogItemCandidate;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\TestCase;

class RemoteCatalogImportDispositionCacheTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use RefreshDatabase;

    #[Test]
    public function second_resolve_hits_cache_and_classifies_once(): void
    {
        Cache::flush();
        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);

        $account = $this->createConnectorAccount();
        $workspace = $account->workspace;

        $scan = app(RemoteCatalogScanService::class)->begin(
            $account,
            SyncDataDomain::Products,
            app(AdobeConnectorAccountTargetSnapshotResolver::class)->resolve($account)->toEnvelopeArray(),
            2,
        );
        app(RemoteCatalogScanService::class)->append($scan, [
            new RemoteCatalogItemCandidate('101', 'SKU-1', 'SKU-1', 'simple'),
            new RemoteCatalogItemCandidate('102', 'SKU-2', 'SKU-2', 'simple'),
        ]);
        app(RemoteCatalogScanService::class)->publish($scan);

        $snapshot = app(AdobeRemoteCatalogProjectionService::class)->currentSnapshot($account);
        $query = app(AdobeRemoteCatalogProjectionService::class)->itemsQuery($account, $snapshot);
        $fingerprint = 'test-fingerprint';
        $cacheKey = RemoteCatalogImportDispositionCache::cacheKey($workspace, $account, (string) $snapshot->id, $fingerprint);

        $cache = app(RemoteCatalogImportDispositionCache::class);

        Cache::spy();

        $first = $cache->resolve($workspace, (string) $snapshot->id, $cacheKey, $query);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $second = $cache->resolve($workspace, (string) $snapshot->id, $cacheKey, $query);

        $queriesOnSecondResolve = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(2, $first['creatable_count']);
        $this->assertSame($first['map'], $second['map']);
        $this->assertSame($first['creatable_count'], $second['creatable_count']);
        Cache::shouldHaveReceived('put')->once();
        $this->assertSame(0, $queriesOnSecondResolve);
    }
}
