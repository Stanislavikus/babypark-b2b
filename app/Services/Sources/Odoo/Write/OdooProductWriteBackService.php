<?php

namespace App\Services\Sources\Odoo\Write;

use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;

final class OdooProductWriteBackService
{
    public function __construct(
        private readonly OdooNameWriteBackService $nameWriter,
        private readonly OdooStatusWriteBackService $statusWriter,
    ) {}

    /**
     * @return array{name: OdooWriteBackPushResult, status: OdooWriteBackPushResult}
     */
    public function pushAll(User $actor, Workspace $workspace, Product $product, bool $dryRun = false): array
    {
        $name = $this->nameWriter->push($actor, $workspace, $product, $dryRun);
        $status = $this->statusWriter->push($actor, $workspace, $product, $dryRun);

        return ['name' => $name, 'status' => $status];
    }
}
