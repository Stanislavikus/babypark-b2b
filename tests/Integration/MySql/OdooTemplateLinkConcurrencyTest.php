<?php

namespace Tests\Integration\MySql;

use App\Enums\ProductLifecycleStatus;
use App\Enums\UserRole;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use App\Support\Workspace\WorkspacePermissions;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkspaceRbacPermissionSeeder;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Concerns\InteractsWithWorkspaceRbac;
use Tests\Support\InteractsWithOdooTestFixtures;
use Tests\TestCase;

final class OdooTemplateLinkConcurrencyTest extends TestCase
{
    use InteractsWithOdooTestFixtures;
    use InteractsWithWorkspaceRbac;

    #[Test]
    public function parallel_template_links_to_same_product_yield_one_success_and_one_already_linked(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL-only concurrency proof.');
        }

        Artisan::call('migrate:fresh');
        $this->seed(WorkspaceSeeder::class);
        $this->seed(WorkspaceRbacPermissionSeeder::class);

        $source = $this->odooSource();
        $workspace = $source->workspace;
        $actor = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);
        $membership = $this->makeWorkspaceMembership($workspace, $actor);
        $role = $this->createRoleWithPermissions(
            $workspace->id,
            'Odoo link concurrency',
            [WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS],
        );
        $this->assignRoleToMembership($membership, $role);

        $upserter = app(SourceRecordUpserter::class);
        $worker = base_path('tests/Support/OdooTemplateLinkConcurrencyWorker.php');

        for ($round = 0; $round < 5; $round++) {
            $product = Product::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'name' => 'Shared target round '.$round,
                'sku' => 'SHARED-R'.$round,
                'is_active' => true,
                'lifecycle_status' => ProductLifecycleStatus::Draft,
            ]);

            ProductVariant::withoutWorkspaceScope()->create([
                'product_id' => $product->id,
                'sku' => 'SHARED-V-R'.$round,
                'is_active' => true,
            ]);

            $externalIds = ['race-'.$round.'-a', 'race-'.$round.'-b'];

            foreach ($externalIds as $externalId) {
                $upserter->upsert($source, SourceRecordInput::make(
                    externalModel: OdooProductReader::SCOPE_TEMPLATE,
                    externalId: $externalId,
                    externalUid: null,
                    parentExternalId: null,
                    sku: 'SKU-'.$externalId,
                    barcode: null,
                    active: true,
                    updatedAt: CarbonImmutable::parse('2026-12-01 10:00:00'),
                    significantFields: ['name' => $externalId, 'variant_count' => 1],
                    snapshot: ['name' => $externalId, 'variant_count' => 1, 'active' => true],
                ));
            }

            $records = SourceRecord::withoutWorkspaceScope()
                ->whereIn('external_id', $externalIds)
                ->orderBy('external_id')
                ->get();

            $outcomes = $this->runParallelTemplateLinks(
                $worker,
                $workspace,
                $actor,
                $source,
                $product,
                $records->all(),
            );

            $summary = 'round='.$round.' outcomes='.json_encode($outcomes, JSON_UNESCAPED_UNICODE);

            $okCount = count(array_filter($outcomes, static fn (string $value): bool => $value === 'ok'));
            $linkedCount = count(array_filter($outcomes, static fn (string $value): bool => str_starts_with($value, 'linked:')));
            $errorCount = count(array_filter($outcomes, static fn (string $value): bool => str_starts_with($value, 'error:')));

            $this->assertSame(1, $okCount, $summary);
            $this->assertSame(1, $linkedCount, $summary);
            $this->assertSame(0, $errorCount, $summary);
            $this->assertSame(
                1,
                SourceRecord::withoutWorkspaceScope()
                    ->whereIn('external_id', $externalIds)
                    ->whereNotNull('product_id')
                    ->count(),
                $summary,
            );
        }
    }

    /**
     * @param  list<SourceRecord>  $records
     * @return list<string>
     */
    private function runParallelTemplateLinks(
        string $worker,
        Workspace $workspace,
        User $actor,
        DataSource $source,
        Product $product,
        array $records,
    ): array {
        $ipcDir = sys_get_temp_dir().'/odoo-link-race-'.uniqid('', true);
        if (! mkdir($ipcDir) && ! is_dir($ipcDir)) {
            $this->fail('Could not create IPC directory.');
        }

        $processes = [];

        foreach ($records as $record) {
            $resultFile = $ipcDir.'/result-'.$record->external_id;
            $processes[] = [
                'result' => $resultFile,
                'process' => new Process([
                    PHP_BINARY,
                    $worker,
                    (string) $workspace->id,
                    (string) $actor->id,
                    (string) $source->id,
                    (string) $record->id,
                    (string) $product->id,
                    $resultFile,
                ], base_path()),
            ];
            $processes[array_key_last($processes)]['process']->setTimeout(120);
            $processes[array_key_last($processes)]['process']->start();
        }

        $outcomes = [];

        foreach ($processes as $entry) {
            $entry['process']->wait();
            $this->assertTrue($entry['process']->isSuccessful());
            $outcomes[] = trim((string) file_get_contents($entry['result']));
        }

        return $outcomes;
    }
}
