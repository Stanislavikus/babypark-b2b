<?php

use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeValidationException;
use App\Services\Sources\Odoo\OdooIntakeQueueService;
use Illuminate\Contracts\Console\Kernel;

$basePath = dirname(__DIR__, 2);

require $basePath.'/vendor/autoload.php';

$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$workspaceId = $argv[1] ?? '';
$userId = $argv[2] ?? '';
$sourceId = $argv[3] ?? '';
$recordId = $argv[4] ?? '';
$productId = $argv[5] ?? '';
$resultPath = $argv[6] ?? '';

$workspace = Workspace::query()->findOrFail($workspaceId);
$user = User::query()->findOrFail($userId);
$source = DataSource::withoutWorkspaceScope()
    ->where('workspace_id', $workspaceId)
    ->findOrFail($sourceId);
$record = SourceRecord::withoutWorkspaceScope()
    ->where('workspace_id', $workspaceId)
    ->whereKey($recordId)
    ->firstOrFail();
$product = Product::withoutWorkspaceScope()
    ->where('workspace_id', $workspaceId)
    ->findOrFail($productId);

$service = app(OdooIntakeQueueService::class);

try {
    $service->linkToProduct($user, $workspace, $source, $record, $product, null);
    file_put_contents($resultPath, 'ok');
} catch (OdooIntakeValidationException $exception) {
    file_put_contents($resultPath, 'linked:'.$exception->getMessage());
} catch (Throwable $exception) {
    $message = mb_substr($exception->getMessage(), 0, 300);
    file_put_contents($resultPath, 'error:'.$exception::class.'|'.$message);
}
