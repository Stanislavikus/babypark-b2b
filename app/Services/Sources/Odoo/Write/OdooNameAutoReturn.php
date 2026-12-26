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
use App\Services\Catalog\Preparation\ProductPreparationService;
use App\Services\Sources\Odoo\OdooConnectorAccess;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooWriteSourceSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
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
        private readonly ProductPreparationService $preparation,
    ) {}

    /** Every switching on starts anew: what came before it is sent only by a button. */
    public function setEnabled(User $actor, DataSource $source, bool $isEnabled): void
    {
        $this->access->assertCanManage($actor, $source->workspace()->firstOrFail());

        DB::transaction(function () use ($source, $isEnabled): void {
            $locked = DataSource::withoutWorkspaceScope()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            if (OdooWriteSourceSettings::from($locked)->returnsNames() === $isEnabled) {
                return;
            }
            $settings = (array) $locked->settings;
            unset($settings['return_names_since']);
            $locked->update(['settings' => $isEnabled ? [...$settings, 'return_names_since' => CarbonImmutable::now('UTC')->toIso8601String()] : $settings]);
        });
    }

    /** @return int names Odoo was asked to take */
    public function run(DataSource $source): int
    {
        $settings = OdooWriteSourceSettings::from($source);

        return $settings->returnsNames() && $settings->isOperational() ? $this->send($source) : 0;
    }

    /**
     * One run for the named cards only, before the switch is turned on for everything. It changes no setting, so nothing goes
     * on by itself after it, also when it fails.
     *
     * @param  array<mixed>  $odooIds
     * @return int names Odoo was asked to take
     */
    public function trial(DataSource $source, array $odooIds): int
    {
        if ($odooIds === [] || ! array_all($odooIds, static fn (mixed $id): bool => is_int($id) && $id > 0)) {
            throw new InvalidArgumentException('A trial needs a list of Odoo ids.');
        }
        $settings = OdooWriteSourceSettings::from($source);
        if ($settings->returnsNames()) {
            throw new InvalidArgumentException('The return of names is switched on, so this would be no trial.');
        }

        return $settings->isOperational() ? $this->send($source, array_values($odooIds)) : 0;
    }

    /**
     * Accepted names that wait for a person, because the data of the product speaks against them.
     *
     * @return array<int, string> product => name
     */
    public function waiting(DataSource $source): array
    {
        if (! OdooWriteSourceSettings::from($source)->returnsNames()) {
            return [];
        }

        $waiting = [];
        foreach ($this->candidates($source, null) as [$record, $product, $name, $isDisputed]) {
            if ($isDisputed) {
                $waiting[(int) $product->id] = $name;
            }
        }

        return $waiting;
    }

    /** @param list<int>|null $trialIds */
    private function send(DataSource $source, ?array $trialIds = null): int
    {
        $workspace = $source->workspace()->firstOrFail();
        $sent = 0;

        foreach ($this->candidates($source, $trialIds) as [$record, $product, $name, $isDisputed]) {
            if ($sent >= self::PER_RUN) {
                break;
            }
            if ($isDisputed) {
                continue;
            }

            try {
                $sent += $this->names->pushAutomated($workspace, $product, $trialIds)->kind === 'completed' ? 1 : 0;
            } catch (Throwable $exception) {
                // One product must not stop the reading or the other names.
                report($exception);
            }
        }

        return $sent;
    }

    /**
     * Approved names Odoo has not answered about yet.
     *
     * @param  list<int>|null  $trialIds  the only cards of a trial, null for the cards created since the switch was turned on
     * @return iterable<array{0: SourceRecord, 1: Product, 2: string, 3: bool}> record, product, name, whether the data speaks against it
     */
    private function candidates(DataSource $source, ?array $trialIds): iterable
    {
        $workspace = $source->workspace()->firstOrFail();
        $settings = OdooWriteSourceSettings::from($source);

        $approved = static fn (): Builder => ProductLocalizedValueProvenance::withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->where('field', LocalizedProductField::Name);
        $records = SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('data_source_id', $source->id)
            ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
            ->where('intake_state', SourceRecordIntakeState::Queued)
            ->where('source_state', SourceRecordState::Active)
            ->when($trialIds !== null, static fn ($query) => $query->whereIn('external_id', array_map(strval(...), $trialIds)))
            ->whereIn('product_id', $approved()
                ->select('product_id')
                ->where('locale', $this->names->locale())
                ->whereIn('origin', [LocalizedValueOrigin::Manual, LocalizedValueOrigin::AiAccepted]))
            ->lazyById(200)
            ->filter(static fn (SourceRecord $record): bool => $trialIds !== null || $settings->returnsNameOf($record));

        foreach ($records->chunk(200) as $chunk) {
            $products = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->findMany($chunk->pluck('product_id'))->keyBy('id');
            $found = [];
            foreach ($chunk as $record) {
                $product = $products->get($record->product_id);
                $name = $product === null ? '' : $this->names->name($workspace, $product);
                // The supplier name must stand in its own field of Odoo before the working name is replaced.
                if ($name !== '' && filled($record->source_snapshot['origin_supplier_name'] ?? null)
                    && $name !== ($record->source_snapshot['name'] ?? null)
                    && $this->gate->prepStateAllowsName($record) && ! $this->isAnswered($record, $name)) {
                    $found[] = [$record, $product, $name];
                }
            }

            // A person who wrote a name has settled what it says. A name of the dictionary is checked against the data of today.
            $composed = array_flip($approved()->whereIn('product_id', $products->keys())->where('locale', $this->names->locale())
                ->where('origin', LocalizedValueOrigin::AiAccepted)->pluck('product_id')->all());
            $names = [];
            foreach ($found as [, $product, $name]) {
                if (isset($composed[$product->id])) {
                    $names[(int) $product->id] = $name;
                }
            }
            $agreed = array_flip($this->preparation->undisputed($workspace, $names, $this->names->locale()));

            foreach ($found as [$record, $product, $name]) {
                yield [$record, $product, $name, isset($names[$product->id]) && ! isset($agreed[$product->id])];
            }
        }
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
