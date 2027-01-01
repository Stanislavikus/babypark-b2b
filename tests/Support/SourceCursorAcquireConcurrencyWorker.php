<?php

use App\Models\DataSource;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Records\SourceCursorStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$basePath = dirname(__DIR__, 2);

require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$workspaceId = $argv[1] ?? '';
$dataSourceId = $argv[2] ?? '';
$scope = $argv[3] ?? '';
$resultPath = $argv[4] ?? '';

if ($workspaceId === '' || $dataSourceId === '' || $scope === '' || $resultPath === '') {
    throw new InvalidArgumentException('workspace, data source, scope, and result path are required.');
}

$dataSource = DataSource::withoutWorkspaceScope()
    ->where('workspace_id', $workspaceId)
    ->whereKey($dataSourceId)
    ->firstOrFail();

/** @var SourceCursorStore $store */
$store = app(SourceCursorStore::class);

DB::connection()->reconnect();

try {
    $token = $store->acquire($dataSource, $scope, 300);

    file_put_contents($resultPath, json_encode([
        'token' => $token,
        'count' => SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('data_source_id', $dataSourceId)
            ->where('scope', $scope)
            ->count(),
    ], JSON_THROW_ON_ERROR));
} catch (Throwable $exception) {
    file_put_contents($resultPath, json_encode([
        'error' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR));

    throw $exception;
}
