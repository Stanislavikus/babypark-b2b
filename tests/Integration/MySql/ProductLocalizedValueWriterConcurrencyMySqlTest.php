<?php

namespace Tests\Integration\MySql;

use App\Models\Product;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\Workspace;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * L-1 invariant 3 on real MySQL: the writer serializes on the product row, so several locales (or a
 * locale and a legacy column write) of the same product written at the same moment never lose each other.
 *
 * Each worker loads its own (soon stale) copy of the product, waits at a barrier and then writes.
 * Skipped on SQLite, which has no row-level locks (same pattern as
 * GovernedDynamicFieldValueWriterConcurrencyMySqlTest).
 */
class ProductLocalizedValueWriterConcurrencyMySqlTest extends TestCase
{
    private const WORKER_SCRIPT = 'tests/Support/ProductLocalizedValueWriterConcurrencyWorker.php';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL-only concurrency proof.');
        }

        Artisan::call('migrate:fresh');
        $this->seed(WorkspaceSeeder::class);
    }

    #[Test]
    public function three_locales_of_one_field_written_at_once_are_all_kept(): void
    {
        $product = $this->makeProduct();
        $ipcDir = $this->makeIpcDir('three-locales');

        $processes = [
            $this->startWorker('set', $product->id, 'name', 'ru', 'Русский', $ipcDir),
            $this->startWorker('set', $product->id, 'name', 'en', 'English', $ipcDir),
            $this->startWorker('set', $product->id, 'name', 'de', 'Deutsch', $ipcDir),
        ];

        $results = $this->runWorkers($processes, $ipcDir, 3);
        $this->assertSame([true, true, true], array_column($results, 'ok'), json_encode($results));

        $row = DB::table('products')->where('id', $product->id)->first();
        $this->assertEquals(
            ['uk' => 'Базова назва', 'ru' => 'Русский', 'en' => 'English', 'de' => 'Deutsch'],
            json_decode($row->name_translations, true),
        );
        $this->assertSame('Базова назва', $row->name, 'The primary-locale projection must not move.');
        $this->assertSame(
            ['de', 'en', 'ru', 'uk'],
            ProductLocalizedValueProvenance::withoutWorkspaceScope()->where('product_id', $product->id)->where('field', 'name')->orderBy('locale')->pluck('locale')->all(),
        );
    }

    #[Test]
    public function different_fields_of_one_product_written_at_once_are_all_kept(): void
    {
        $product = $this->makeProduct(['description' => '<p>Опис</p>']);
        $ipcDir = $this->makeIpcDir('two-fields');

        $processes = [
            $this->startWorker('set', $product->id, 'name', 'ru', 'Русский', $ipcDir),
            $this->startWorker('set', $product->id, 'description', 'ru', '<p>Описание</p>', $ipcDir),
        ];

        $results = $this->runWorkers($processes, $ipcDir, 2);
        $this->assertSame([true, true], array_column($results, 'ok'), json_encode($results));

        $row = DB::table('products')->where('id', $product->id)->first();
        $this->assertEquals(['uk' => 'Базова назва', 'ru' => 'Русский'], json_decode($row->name_translations, true));
        $this->assertEquals(['uk' => '<p>Опис</p>', 'ru' => '<p>Описание</p>'], json_decode($row->description_translations, true));
    }

    #[Test]
    public function a_legacy_column_save_and_a_locale_write_at_once_keep_both(): void
    {
        $product = $this->makeProduct();
        $ipcDir = $this->makeIpcDir('legacy-vs-writer');

        $processes = [
            $this->startWorker('legacy', $product->id, 'name', 'uk', 'Нова базова назва', $ipcDir),
            $this->startWorker('set', $product->id, 'name', 'ru', 'Русский', $ipcDir),
        ];

        $results = $this->runWorkers($processes, $ipcDir, 2);
        $this->assertSame([true, true], array_column($results, 'ok'), json_encode($results));

        $row = DB::table('products')->where('id', $product->id)->first();
        $this->assertEquals(['uk' => 'Нова базова назва', 'ru' => 'Русский'], json_decode($row->name_translations, true));
        $this->assertSame('Нова базова назва', $row->name);
    }

    #[Test]
    public function clearing_the_primary_name_at_once_with_a_locale_write_never_leaves_name_empty(): void
    {
        $product = $this->makeProduct();
        $ipcDir = $this->makeIpcDir('clear-vs-set');

        $processes = [
            $this->startWorker('clear', $product->id, 'name', 'uk', '', $ipcDir),
            $this->startWorker('set', $product->id, 'name', 'ru', 'Русский', $ipcDir),
        ];

        $results = $this->runWorkers($processes, $ipcDir, 2, requireOk: false);

        $row = DB::table('products')->where('id', $product->id)->first();
        $translations = json_decode($row->name_translations, true);

        // Either order is valid: clear-then-set is rejected (it would empty `name`), set-then-clear succeeds.
        $this->assertArrayHasKey('ru', $translations, json_encode($results));
        $this->assertNotSame('', trim((string) $row->name));
        $this->assertContains($row->name, ['Базова назва', 'Русский']);
        $this->assertSame($translations['uk'] ?? $translations['ru'], $row->name);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /** @param array<string, mixed> $attributes */
    private function makeProduct(array $attributes = []): Product
    {
        $workspace = Workspace::query()->where('is_default', true)->firstOrFail();

        return Product::withoutWorkspaceScope()->create(array_merge([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'L1-MYSQL-'.Str::random(8),
            'name' => 'Базова назва',
            'is_active' => true,
        ], $attributes));
    }

    private function makeIpcDir(string $prefix): string
    {
        $dir = sys_get_temp_dir().'/l1-localized-'.$prefix.'-'.uniqid('', true);
        if (! mkdir($dir, 0777, true) && ! is_dir($dir)) {
            $this->fail("Could not create IPC dir {$dir}");
        }

        return $dir;
    }

    private function startWorker(string $mode, int $productId, string $field, string $locale, string $text, string $ipcDir): Process
    {
        $process = new Process([
            PHP_BINARY,
            base_path(self::WORKER_SCRIPT),
            $mode,
            (string) $productId,
            $field,
            $locale,
            $text,
            $ipcDir,
        ], base_path());
        $process->setTimeout(60);
        $process->start();

        return $process;
    }

    /**
     * @param  list<Process>  $processes
     * @return list<array<string, mixed>>
     */
    private function runWorkers(array $processes, string $ipcDir, int $expectedCount, bool $requireOk = true): array
    {
        $this->waitForFiles($ipcDir, '*.ready', $expectedCount, 'Workers did not reach the READY barrier.');
        file_put_contents($ipcDir.'/go', '1');

        foreach ($processes as $process) {
            $process->wait();
            if ($requireOk) {
                $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
            }
        }

        $this->waitForFiles($ipcDir, '*.result', $expectedCount, 'Workers did not write all result files.');

        return array_map(
            fn (string $file): array => (array) json_decode((string) file_get_contents($file), true),
            glob($ipcDir.'/*.result') ?: [],
        );
    }

    private function waitForFiles(string $ipcDir, string $pattern, int $expectedCount, string $failureMessage): void
    {
        $deadline = microtime(true) + 30.0;

        while (microtime(true) < $deadline) {
            if (count(glob($ipcDir.'/'.$pattern) ?: []) === $expectedCount) {
                return;
            }

            usleep(50_000);
        }

        $this->fail($failureMessage.' Expected '.$expectedCount.', got '.count(glob($ipcDir.'/'.$pattern) ?: []).'.');
    }
}
