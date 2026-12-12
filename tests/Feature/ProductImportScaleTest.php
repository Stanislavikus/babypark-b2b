<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Services\ProductImport\ProductImportWorkbench;
use App\Support\Workspace\WorkspaceContext;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductImportScaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_50000_rows_are_staged_and_only_one_remote_page_is_returned(): void
    {
        $overallStarted = hrtime(true);
        $this->seed(WorkspaceSeeder::class);
        $workspace = Workspace::query()->where('is_default', true)->firstOrFail();
        app(WorkspaceContext::class)->reset();
        $user = User::factory()->create();
        Storage::fake('local');

        $source = tempnam(sys_get_temp_dir(), 'product-import-scale-');
        $this->assertIsString($source);
        $stream = fopen($source, 'wb');
        $this->assertIsResource($stream);
        fputcsv($stream, ['SKU', 'Name', 'Price']);

        for ($row = 1; $row <= ProductImportWorkbench::MAX_ROWS; $row++) {
            fputcsv($stream, [
                '00'.str_pad((string) $row, 8, '0', STR_PAD_LEFT),
                'Synthetic product '.$row,
                number_format(($row % 10000) / 100, 2, '.', ''),
            ]);
        }
        fclose($stream);

        $workbench = app(ProductImportWorkbench::class);
        $startedAt = hrtime(true);
        $session = $workbench->begin($user, $workspace, $source, 'csv', 'synthetic-50000.csv');
        $beginMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);
        $startedAt = hrtime(true);
        $metrics = $workbench->buildDraft(
            $user,
            $workspace,
            $session['id'],
            'CSV',
            1,
            'UTF-8',
            ',',
            '.',
            [
                0 => ['binding_id' => 'sku', 'code' => 'sku', 'label' => 'SKU', 'data_type' => 'text', 'required' => false, 'unit' => 'none'],
                1 => ['binding_id' => 'name', 'code' => 'name', 'label' => 'Name', 'data_type' => 'text', 'required' => true, 'unit' => 'none'],
                2 => ['binding_id' => 'price', 'code' => 'price', 'label' => 'Price', 'data_type' => 'decimal', 'required' => true, 'unit' => 'none'],
            ],
        );
        $buildMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);

        $startedAt = hrtime(true);
        $page = $workbench->grid($user, $workspace, $session['id'], [
            'page' => 1,
            'size' => 50,
            'sorters' => [['field' => 'source_row', 'dir' => 'desc']],
        ], '', false);
        $gridMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);
        $payload = json_encode($page, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $payloadBytes = strlen($payload);

        $startedAt = hrtime(true);
        $summary = $workbench->summary($user, $workspace, $session['id']);
        $summaryMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);
        $totalMs = round((hrtime(true) - $overallStarted) / 1_000_000, 2);
        $benchmark = [
            'rows' => $summary['total'],
            'ready_rows' => $summary['ready'],
            'error_rows' => $summary['errors'],
            'source_bytes' => filesize($source),
            'begin_ms' => $beginMs,
            'build_ms' => $buildMs,
            'build_metric_ms' => $metrics['elapsed_ms'],
            'grid_ms' => $gridMs,
            'summary_ms' => $summaryMs,
            'total_ms' => $totalMs,
            'php_peak_memory_bytes' => memory_get_peak_usage(true),
            'workbench_peak_memory_bytes' => $metrics['peak_memory_bytes'],
            'page_rows' => count($page['data']),
            'page_payload_bytes' => $payloadBytes,
            'grid_reported_payload_bytes' => $summary['browser_payload_bytes'],
        ];

        $output = getenv('PRODUCT_IMPORT_BENCHMARK_OUTPUT');
        if (is_string($output) && $output !== '') {
            $directory = dirname($output);
            if (! is_dir($directory)) {
                mkdir($directory, 0775, true);
            }
            file_put_contents($output, json_encode($benchmark, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
        }
        $summaryFile = getenv('GITHUB_STEP_SUMMARY');
        if (is_string($summaryFile) && $summaryFile !== '') {
            file_put_contents($summaryFile, "\n### Product import 50,000-row benchmark\n\n".json_encode($benchmark, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
        }
        fwrite(STDOUT, 'PRODUCT_IMPORT_BENCHMARK '.json_encode($benchmark, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);

        $this->assertSame(50_000, $summary['total']);
        $this->assertSame(50_000, $summary['ready']);
        $this->assertSame(0, $summary['errors']);
        $this->assertSame(50_000, $page['total_rows']);
        $this->assertSame(1_000, $page['last_page']);
        $this->assertCount(50, $page['data']);
        $this->assertLessThan(1_000_000, $payloadBytes, 'The page payload must contain only the requested 50-row page.');
        $this->assertSame(50_000, $metrics['rows']);

        @unlink($source);
        Storage::disk('local')->deleteDirectory('product-imports/'.$workspace->getKey().'/'.$user->getAuthIdentifier());
    }
}
