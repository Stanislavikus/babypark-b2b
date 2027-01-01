<?php

use App\Enums\LocalizedValueOrigin;
use App\Models\Product;
use App\Services\Localization\ProductLocalizedValueWriter;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// usage: worker.php <set|clear|legacy> <productId> <field> <locale> <text> <ipcDir>
$mode = $argv[1] ?? null;
$productId = $argv[2] ?? null;
$field = $argv[3] ?? null;
$locale = $argv[4] ?? null;
$text = $argv[5] ?? '';
$ipcDir = $argv[6] ?? null;

if (! $mode || ! $productId || ! $field || ! $ipcDir) {
    fwrite(STDERR, "Missing worker arguments.\n");
    exit(2);
}

if (! is_dir($ipcDir) && ! mkdir($ipcDir, 0777, true) && ! is_dir($ipcDir)) {
    fwrite(STDERR, "Cannot create IPC dir {$ipcDir}\n");
    exit(2);
}

$pid = (string) getmypid();
$readyFile = $ipcDir.'/'.$pid.'.ready';
$goFile = $ipcDir.'/go';
$resultFile = $ipcDir.'/'.$pid.'.result';

// Load the product BEFORE the barrier: every worker holds a stale copy when the writes start.
$product = Product::withoutWorkspaceScope()->findOrFail((int) $productId);

file_put_contents($readyFile, '1');

$deadline = microtime(true) + 30.0;
while (! is_file($goFile) && microtime(true) < $deadline) {
    usleep(50_000);
}

if (! is_file($goFile)) {
    file_put_contents($resultFile, json_encode(['ok' => false, 'class' => 'BarrierTimeout', 'message' => 'Worker timed out waiting for GO marker.'], JSON_THROW_ON_ERROR));
    exit(1);
}

try {
    $writer = app(ProductLocalizedValueWriter::class);

    if ($mode === 'set') {
        $result = $writer->set($product, $field, (string) $locale, $text, LocalizedValueOrigin::Manual);
        file_put_contents($resultFile, json_encode(['ok' => true, 'status' => $result->status], JSON_THROW_ON_ERROR));
        exit(0);
    }

    if ($mode === 'clear') {
        $result = $writer->clear($product, $field, (string) $locale);
        file_put_contents($resultFile, json_encode(['ok' => true, 'status' => $result->status], JSON_THROW_ON_ERROR));
        exit(0);
    }

    if ($mode === 'legacy') {
        $product->{$field} = $text;
        $product->save();
        file_put_contents($resultFile, json_encode(['ok' => true, 'status' => 'saved'], JSON_THROW_ON_ERROR));
        exit(0);
    }

    fwrite(STDERR, "Unknown mode {$mode}\n");
    exit(2);
} catch (Throwable $e) {
    file_put_contents($resultFile, json_encode(['ok' => false, 'class' => $e::class, 'reason' => $e->reason ?? null, 'message' => $e->getMessage()], JSON_THROW_ON_ERROR));
    exit(1);
}
