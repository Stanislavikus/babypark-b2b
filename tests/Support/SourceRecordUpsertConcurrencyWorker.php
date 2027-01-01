<?php

use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordUpserter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$basePath = dirname(__DIR__, 2);

require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$workspaceId = $argv[1] ?? '';
$dataSourceId = $argv[2] ?? '';
$resultPath = $argv[3] ?? '';

if ($workspaceId === '' || $dataSourceId === '' || $resultPath === '') {
    throw new InvalidArgumentException('workspace, data source, and result path are required.');
}

$dataSource = DataSource::withoutWorkspaceScope()
    ->where('workspace_id', $workspaceId)
    ->whereKey($dataSourceId)
    ->firstOrFail();

/** @var SourceRecordUpserter $upserter */
$upserter = app(SourceRecordUpserter::class);

DB::connection()->reconnect();

try {
    $result = $upserter->upsert($dataSource, SourceRecordInput::make(
        externalModel: 'product.template',
        externalId: 'parallel-key',
        externalUid: null,
        parentExternalId: null,
        sku: 'PAR-SKU',
        barcode: null,
        active: true,
        updatedAt: null,
        significantFields: ['name' => 'Parallel item'],
        snapshot: ['name' => 'Parallel item'],
    ));

    file_put_contents($resultPath, json_encode([
        'record_id' => $result->record->id,
        'count' => SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('data_source_id', $dataSourceId)
            ->where('external_model', 'product.template')
            ->where('external_id', 'parallel-key')
            ->count(),
    ], JSON_THROW_ON_ERROR));
} catch (Throwable $exception) {
    file_put_contents($resultPath, json_encode([
        'error' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR));

    throw $exception;
}
