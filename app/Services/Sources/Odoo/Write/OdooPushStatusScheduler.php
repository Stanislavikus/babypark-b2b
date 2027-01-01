<?php

namespace App\Services\Sources\Odoo\Write;

use App\Jobs\Sources\PushOdooStatusJob;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooDataSourceLocator;
use App\Services\Sources\Odoo\OdooWriteSourceSettings;
use Throwable;

final class OdooPushStatusScheduler
{
    public function __construct(
        private readonly OdooDataSourceLocator $dataSourceLocator,
        private readonly OdooWriteBackContextResolver $contextResolver,
        private readonly OdooWriteBackGate $gate,
    ) {}

    /**
     * Never throws: Odoo status write-back must not break Magento export or classification saves.
     * Any Throwable is reported and swallowed here so every call site stays unchanged.
     */
    public function scheduleIfEligible(int|Product $product): void
    {
        try {
            $this->schedule($product);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function schedule(int|Product $product): void
    {
        $product = $product instanceof Product
            ? $product
            : Product::withoutWorkspaceScope()->find($product);

        if ($product === null) {
            return;
        }

        $workspace = Workspace::query()->find($product->workspace_id);
        if ($workspace === null) {
            return;
        }

        $source = $this->dataSourceLocator->forWorkspace($workspace);
        if ($source === null) {
            return;
        }

        $writeSettings = OdooWriteSourceSettings::from($source);
        $record = $this->contextResolver->templateRecord($source, $product);

        if ($this->gate->skipReasonForCommon($source, $writeSettings, $record, $product) !== null) {
            return;
        }

        if (! $writeSettings->isOperational()) {
            return;
        }

        PushOdooStatusJob::dispatch((int) $product->id)->afterCommit();
    }
}
