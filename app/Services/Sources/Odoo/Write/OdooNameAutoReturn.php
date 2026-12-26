<?php

namespace App\Services\Sources\Odoo\Write;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Enums\SourceRecordIntakeState;
use App\Enums\SourceRecordState;
use App\Enums\SourceWriteOperationStatus;
use App\Enums\SourceWriteOperationType;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\SourceRecord;
use App\Models\SourceWriteOperation;
use App\Models\User;
use App\Services\Sources\Odoo\OdooConnectorAccess;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooWriteSourceSettings;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends approved names of new products back to Odoo after a read (ADR-035). Off until a person switches it on.
 * Approved means written by a person or accepted from the names dictionary, never a name as it came from a source.
 */
final class OdooNameAutoReturn
{
    private const int PER_RUN = 50;

    private const int ATTEMPTS = 3;

    public function __construct(
        private readonly OdooNameWriteBackService $names,
        private readonly OdooWriteBackGate $gate,
        private readonly OdooConnectorAccess $access,
    ) {}

    public function setEnabled(User $actor, DataSource $source, bool $isEnabled): void
    {
        $this->access->assertCanManage($actor, $source->workspace()->firstOrFail());

        DB::transaction(function () use ($source, $isEnabled): void {
            $locked = DataSource::withoutWorkspaceScope()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            $locked->update(['settings' => [...(array) $locked->settings, 'return_names' => $isEnabled]]);
        });
    }

    /**
     * Limits the automatic return to a few cards for a trial. The limit stays when the switch is turned off and on.
     *
     * @param  list<int>|null  $odooIds  null takes the limit away
     */
    public function limitTo(DataSource $source, ?array $odooIds): void
    {
        DB::transaction(function () use ($source, $odooIds): void {
            $locked = DataSource::withoutWorkspaceScope()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            $locked->update(['settings' => [...(array) $locked->settings, 'return_names_only' => $odooIds]]);
        });
    }

    /** @return int names Odoo was asked to take */
    public function run(DataSource $source): int
    {
        $settings = OdooWriteSourceSettings::from($source);
        if (! $settings->returnsNames || ! $settings->isOperational()) {
            return 0;
        }

        $workspace = $source->workspace()->firstOrFail();
        $locale = strtok((string) config('odoo.write.lang'), '_');
        $sent = 0;

        $records = SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->where('intake_state', SourceRecordIntakeState::Queued)
            ->where('source_state', SourceRecordState::Active)
            ->when($settings->returnNamesOnly !== null, static fn ($query) => $query->whereIn('external_id', array_map(strval(...), $settings->returnNamesOnly)))
            ->whereIn('product_id', ProductLocalizedValueProvenance::withoutGlobalScopes()
                ->select('product_id')
                ->where('workspace_id', $workspace->id)
                ->where('field', LocalizedProductField::Name)
                ->where('locale', $locale)
                ->whereIn('origin', [LocalizedValueOrigin::Manual, LocalizedValueOrigin::AiAccepted]))
            ->lazyById(200);

        foreach ($records as $record) {
            if ($sent >= self::PER_RUN) {
                break;
            }

            $product = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->find($record->product_id);
            // The supplier name must stand in its own field of Odoo before the working name is replaced.
            if ($product === null || blank($record->source_snapshot['origin_supplier_name'] ?? null)
                || $product->name === ($record->source_snapshot['name'] ?? null)
                || ! $this->gate->prepStateAllowsName($record) || $this->isAnswered($record, (string) $product->name)) {
                continue;
            }

            try {
                $sent += $this->names->pushAutomated($workspace, $product)->kind === 'completed' ? 1 : 0;
            } catch (Throwable $exception) {
                // One product must not stop the reading or the other names.
                report($exception);
            }
        }

        return $sent;
    }

    /** Odoo has already answered about this very name, or did not take it several times. */
    private function isAnswered(SourceRecord $record, string $name): bool
    {
        $asked = SourceWriteOperation::withoutWorkspaceScope()
            ->where('workspace_id', $record->workspace_id)
            ->where('source_record_id', $record->id)
            ->where('operation', SourceWriteOperationType::SetName)
            ->where('intended_value', $name)
            ->pluck('status');

        return $asked->contains(fn (SourceWriteOperationStatus $status): bool => $status !== SourceWriteOperationStatus::Failed)
            || $asked->count() >= self::ATTEMPTS;
    }
}
