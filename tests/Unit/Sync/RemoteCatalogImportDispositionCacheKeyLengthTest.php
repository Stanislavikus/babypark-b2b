<?php

namespace Tests\Unit\Sync;

use App\Services\RemoteCatalog\Import\RemoteCatalogImportDispositionCache;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportRunService;
use Database\Seeders\ConnectorFoundationSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionMethod;
use Tests\Concerns\CreatesConnectorAccountFixtures;
use Tests\TestCase;

class RemoteCatalogImportDispositionCacheKeyLengthTest extends TestCase
{
    use CreatesConnectorAccountFixtures;
    use RefreshDatabase;

    #[Test]
    public function remote_catalog_import_cache_keys_stay_within_database_store_limit_with_uuid_generation(): void
    {
        $this->seed(WorkspaceSeeder::class);
        $this->seed(ConnectorFoundationSeeder::class);

        $account = $this->createConnectorAccount();
        $workspace = $account->workspace;
        $generation = (string) Str::uuid();
        $snapshotId = (string) Str::uuid();
        $fingerprint = hash('sha256', 'worst-case-fingerprint');

        Cache::forever(
            RemoteCatalogImportDispositionCache::generationCacheKey($workspace, $account),
            $generation,
        );

        $this->assertPrefixedKeyWithinLimit(
            RemoteCatalogImportDispositionCache::cacheKey($workspace, $account, $snapshotId, $fingerprint),
        );
        $this->assertPrefixedKeyWithinLimit(
            RemoteCatalogImportDispositionCache::generationCacheKey($workspace, $account),
        );

        $runService = (new ReflectionClass(RemoteCatalogImportRunService::class))->newInstanceWithoutConstructor();
        foreach (['stateKey', 'lockKey', 'dispatchLockKey'] as $methodName) {
            $method = new ReflectionMethod(RemoteCatalogImportRunService::class, $methodName);
            $logicalKey = $method->invoke($runService, $workspace, $account);
            $this->assertPrefixedKeyWithinLimit($logicalKey);
        }
    }

    private function assertPrefixedKeyWithinLimit(string $logicalKey): void
    {
        $prefixed = (string) config('cache.prefix').$logicalKey;

        $this->assertGreaterThanOrEqual(100, strlen($prefixed), $logicalKey);
        $this->assertLessThanOrEqual(255, strlen($prefixed), $logicalKey);
    }
}
