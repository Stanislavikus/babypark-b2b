<?php

namespace App\Services\Sources\Odoo\Write;

use App\Jobs\Sources\PushOdooStatusJob;
use App\Models\DataSource;
use App\Models\OdooStatusHold;
use App\Models\SourceRecord;
use App\Models\User;
use App\Services\Sources\Odoo\OdooConnectorAccess;
use App\Services\Sources\Odoo\OdooWriteSourceSettings;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A section of a store is renamed or a mapping is changed without touching a product. So every card Odoo may receive is compared
 * anew; only a card whose status really differs is sent.
 */
final class OdooStatusRecheck
{
    public function __construct(private readonly OdooConnectorAccess $access) {}

    /** The store whose sections Odoo shows. Every card is compared with it at once. */
    public function nameStore(User $actor, DataSource $source, ?string $storeId): void
    {
        $this->access->assertCanManage($actor, $source->workspace()->firstOrFail());
        if ($storeId !== null && ! OdooWriteBackAdobeResolver::stores((string) $source->workspace_id)->contains('id', $storeId)) {
            throw new InvalidArgumentException(__('odoo.errors.access_denied'));
        }
        DB::transaction(static function () use ($source, $storeId): void {
            $locked = DataSource::withoutWorkspaceScope()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            $locked->update(['settings' => [...(array) $locked->settings, OdooWriteBackAdobeResolver::STORE => $storeId]]);
        });
        $this->run($source->refresh());
    }

    /** @return int cards that will be compared */
    public function run(DataSource $source, bool $onlyHeld = false): int
    {
        $settings = OdooWriteSourceSettings::from($source);
        if (! $settings->isOperational()) {
            return 0;
        }
        $ids = SourceRecord::withoutWorkspaceScope()->where('workspace_id', $source->workspace_id)->where('data_source_id', $source->id)
            ->where('external_model', 'product.template')->whereNotNull('product_id')
            ->whereIn('external_id', array_map(strval(...), $settings->writeScope->odooIds))
            ->when($onlyHeld, static fn ($query) => $query->whereIn('product_id', OdooStatusHold::withoutWorkspaceScope()->where('workspace_id', $source->workspace_id)->select('product_id')))
            ->orderBy('product_id')->pluck('product_id');
        foreach ($ids as $id) {
            PushOdooStatusJob::dispatch((int) $id)->afterCommit();
        }

        return $ids->count();
    }
}
