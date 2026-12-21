<?php

namespace App\Jobs\Sources;

use App\Models\Product;
use App\Services\Sources\Odoo\Write\OdooStatusWriteBackService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class PushOdooStatusJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 30;

    public function __construct(
        public readonly int $productId,
    ) {
        $this->delay(30);
    }

    public function uniqueId(): string
    {
        return 'push-odoo-status:'.$this->productId;
    }

    public function handle(OdooStatusWriteBackService $statusWriter): void
    {
        $product = Product::withoutWorkspaceScope()->find($this->productId);
        if ($product === null) {
            return;
        }

        try {
            $statusWriter->pushAutomated($product);
        } catch (Throwable $exception) {
            // Isolated from Magento export / classification flows: reported, never rethrown, no extra retries.
            report($exception);
        }
    }
}
