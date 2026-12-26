<?php

namespace App\Jobs\Sources;

use App\Enums\DataSourceType;
use App\Enums\SourceSyncCursorState;
use App\Models\DataSource;
use App\Models\SourceSyncCursor;
use App\Services\Catalog\Preparation\ProductPreparationService;
use App\Services\Sources\Odoo\OdooAutoIntakeService;
use App\Services\Sources\Odoo\OdooBrandMappingService;
use App\Services\Sources\Odoo\OdooCategoryReader;
use App\Services\Sources\Odoo\OdooImportLagCheck;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\Write\OdooNameAutoReturn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class OdooReadJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        private readonly string $dataSourceId,
        private readonly ?string $scope = null,
        private readonly bool $skipCategoryRead = false,
    ) {}

    public function handle(
        OdooProductReader $productReader,
        OdooCategoryReader $categoryReader,
        OdooAutoIntakeService $autoIntakeService,
        OdooBrandMappingService $brandMapping,
        ProductPreparationService $preparation,
        OdooImportLagCheck $lagCheck,
        OdooNameAutoReturn $nameReturn,
    ): void {
        $source = DataSource::withoutWorkspaceScope()->whereKey($this->dataSourceId)->first();

        if ($source === null || $source->type !== DataSourceType::Odoo || ! $source->is_active) {
            return;
        }

        if ($this->sourceInAuthFailed($source)) {
            return;
        }

        $productReader->run($source, $this->scope, false);

        if (! $this->skipCategoryRead) {
            $categoryReader->run($source, false);
            $lagCheck->run($source->fresh());
        }

        $autoIntakeService->runForSource($source->fresh(), dryRun: false);
        $brandMapping->fillProducts($source);
        $preparation->prepareNew($source->workspace()->firstOrFail(), (string) $source->id);
        $nameReturn->run($source->fresh());
    }

    public function continuationScope(): ?string
    {
        return $this->scope;
    }

    public function skipsCategoryRead(): bool
    {
        return $this->skipCategoryRead;
    }

    private function sourceInAuthFailed(DataSource $source): bool
    {
        return SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->where('data_source_id', $source->id)
            ->where('state', SourceSyncCursorState::AuthFailed)
            ->exists();
    }
}
