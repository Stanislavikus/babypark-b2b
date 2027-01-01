<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$tables = [
    'products',
    'product_variants',
    'product_field_values',
    'variant_field_values',
    'price_lists',
    'price_list_items',
    'product_prices',
    'product_stocks',
    'stocks',
    'inventory_records',
];

$counts = [];
foreach ($tables as $table) {
    $counts[$table] = Schema::hasTable($table) ? DB::table($table)->count() : null;
}

echo json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
