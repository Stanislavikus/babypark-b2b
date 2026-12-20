<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceRecordIntakeState;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SourceRecord;
use App\Models\Workspace;
use App\Services\Catalog\MasterProductDraftCreator;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeAlreadyProcessedException;
use App\Services\Sources\Records\SourceRecordConflictDetector;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class OdooIntakeQueueService
{
    public const int BULK_LIMIT = 100;

    public function __construct(
        private readonly OdooIntakeQueueQuery $queueQuery,
        private readonly MasterProductDraftCreator $draftCreator,
        private readonly SourceRecordConflictDetector $conflictDetector,
    ) {}

    public function dismiss(SourceRecord $record, ?string $reason = null): SourceRecord
    {
        return $this->mutateIntake($record, function (SourceRecord $locked) use ($reason): void {
            $locked->intake_state = SourceRecordIntakeState::Dismissed;
            $snapshot = is_array($locked->source_snapshot) ? $locked->source_snapshot : [];
            if ($reason !== null && $reason !== '') {
                $snapshot['dismiss_reason'] = $reason;
            }
            $locked->source_snapshot = $snapshot;
        });
    }

    public function restoreToQueue(SourceRecord $record): SourceRecord
    {
        return $this->mutateIntake($record, function (SourceRecord $locked): void {
            $locked->intake_state = SourceRecordIntakeState::Queued;
        });
    }

    public function addBaselineToQueue(SourceRecord $record): SourceRecord
    {
        return $this->mutateIntake($record, function (SourceRecord $locked): void {
            if ($locked->intake_state !== SourceRecordIntakeState::Baseline) {
                throw new InvalidArgumentException(__('odoo.intake.errors.not_baseline'));
            }

            $locked->intake_state = SourceRecordIntakeState::Queued;
        });
    }

    /**
     * @param  array{name: string, sku?: ?string, barcode_ean?: ?string, category_id?: ?string}  $input
     */
    public function createCard(Workspace $workspace, DataSource $dataSource, SourceRecord $record, array $input): Product
    {
        if ($record->external_model !== OdooProductReader::SCOPE_TEMPLATE) {
            throw new InvalidArgumentException('Only template rows can create cards.');
        }

        if ($record->conflict_code !== null) {
            throw new InvalidArgumentException(__('odoo.intake.errors.conflict_blocks_create'));
        }

        $variantCount = (int) ($record->source_snapshot['variant_count'] ?? 1);
        $variantRows = $variantCount > 1 ? $this->queueQuery->variantRowsForTemplate($record) : [];

        if ($variantCount > 1 && count($variantRows) !== $variantCount) {
            throw new InvalidArgumentException(__('odoo.intake.errors.family_variants_incomplete'));
        }

        return DB::transaction(function () use ($workspace, $dataSource, $record, $input, $variantCount, $variantRows): Product {
            $locked = $this->lockTemplateRow($record);

            $variantsPayload = [];

            if ($variantCount > 1) {
                foreach ($variantRows as $variantRecord) {
                    $variantsPayload[] = [
                        'source_record_id' => (string) $variantRecord->id,
                        'sku' => $variantRecord->sku,
                        'barcode_ean' => $variantRecord->barcode,
                        'attributes' => $this->attributesFromSnapshot($variantRecord),
                    ];
                }
            }

            $productInput = [
                'name' => $input['name'],
                'sku' => $input['sku'] ?? ($variantCount === 1 ? $record->sku : null),
                'barcode_ean' => $input['barcode_ean'] ?? ($variantCount === 1 ? $record->barcode : null),
                'category_id' => $input['category_id'] ?? null,
            ];

            $product = $variantsPayload === []
                ? $this->draftCreator->create($workspace, $productInput)
                : $this->draftCreator->createWithVariants($workspace, $productInput, $variantsPayload);

            $product->forceFill([
                'data_source_id' => $dataSource->id,
            ])->save();

            $this->linkTemplate($locked, $product);

            if ($variantsPayload === []) {
                $variant = $product->variants()->first();
                if ($variant instanceof ProductVariant) {
                    $this->linkVariantRecord($locked, $product, $variant);
                }
            } else {
                $linkedVariants = $product->variants()->get()->keyBy(fn (ProductVariant $v): string => (string) ($v->sku ?? ''));

                foreach ($variantRows as $variantRecord) {
                    $variantRow = SourceRecord::withoutWorkspaceScope()
                        ->whereKey($variantRecord->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $skuKey = (string) ($variantRow->sku ?? '');
                    $variant = $linkedVariants->get($skuKey);

                    if (! $variant instanceof ProductVariant) {
                        throw new InvalidArgumentException(__('odoo.intake.errors.variant_link_failed'));
                    }

                    $this->linkVariantRecord($variantRow, $product, $variant);
                }
            }

            $this->conflictDetector->reapplyForDataSource(
                (string) $workspace->id,
                (string) $dataSource->id,
            );

            return $product->fresh(['variants']);
        });
    }

    public function linkToProduct(SourceRecord $record, Product $product, ?ProductVariant $variant = null): void
    {
        DB::transaction(function () use ($record, $product, $variant): void {
            $locked = $this->lockTemplateRow($record);

            if ($locked->external_model === OdooProductReader::SCOPE_TEMPLATE) {
                $locked->product_id = $product->id;
                $locked->save();

                $variantCount = (int) ($locked->source_snapshot['variant_count'] ?? 1);

                if ($variantCount > 1 && $variant !== null) {
                    throw new InvalidArgumentException(__('odoo.intake.errors.link_template_only_for_family'));
                }

                if ($variantCount === 1) {
                    $targetVariant = $variant ?? $product->variants()->first();
                    if ($targetVariant instanceof ProductVariant) {
                        $this->linkVariantRecord($locked, $product, $targetVariant);
                    }
                }

                return;
            }

            if ($variant === null) {
                throw new InvalidArgumentException(__('odoo.intake.errors.variant_required'));
            }

            $this->linkVariantRecord($locked, $product, $variant);
        });
    }

    /**
     * @param  list<string>  $recordIds
     * @return array{created: int, skipped: int, failed: int, errors: list<string>}
     */
    public function bulkCreateCards(Workspace $workspace, DataSource $dataSource, array $recordIds, array $inputByRecordId): array
    {
        $ids = array_values(array_unique(array_filter($recordIds, static fn ($id): bool => is_string($id) && $id !== '')));

        if (count($ids) > self::BULK_LIMIT) {
            throw new InvalidArgumentException(__('odoo.intake.errors.bulk_limit', ['limit' => self::BULK_LIMIT]));
        }

        $created = 0;
        $skipped = 0;
        $failed = 0;
        $errors = [];

        foreach ($ids as $id) {
            $record = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('data_source_id', $dataSource->id)
                ->whereKey($id)
                ->first();

            if ($record === null) {
                $failed++;
                $errors[] = __('odoo.intake.errors.record_missing', ['id' => $id]);

                continue;
            }

            if ($record->conflict_code !== null) {
                $skipped++;

                continue;
            }

            try {
                $input = $inputByRecordId[$id] ?? ['name' => (string) ($record->source_snapshot['name'] ?? __('odoo.intake.default_product_name'))];
                $this->createCard($workspace, $dataSource, $record, $input);
                $created++;
            } catch (OdooIntakeAlreadyProcessedException) {
                $skipped++;
            } catch (\Throwable $exception) {
                $failed++;
                $errors[] = $exception->getMessage();
            }
        }

        return [
            'created' => $created,
            'skipped' => $skipped,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $pairs
     * @return array<string, string>
     */
    private function attributesFromSnapshot(SourceRecord $record): array
    {
        $pairs = $record->source_snapshot['variant_attributes'] ?? [];

        if (! is_array($pairs)) {
            return [];
        }

        $attributes = [];

        foreach ($pairs as $pair) {
            if (is_array($pair) && isset($pair[0], $pair[1])) {
                $attributes[(string) $pair[0]] = (string) $pair[1];
            }
        }

        return $attributes;
    }

    private function lockTemplateRow(SourceRecord $record): SourceRecord
    {
        $locked = SourceRecord::withoutWorkspaceScope()
            ->whereKey($record->id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($locked->product_id !== null || $locked->product_variant_id !== null) {
            throw new OdooIntakeAlreadyProcessedException;
        }

        return $locked;
    }

    private function linkTemplate(SourceRecord $template, Product $product): void
    {
        $template->product_id = $product->id;
        $template->save();
    }

    private function linkVariantRecord(SourceRecord $record, Product $product, ProductVariant $variant): void
    {
        $record->product_id = $product->id;
        $record->product_variant_id = $variant->id;
        $record->save();
    }

    /**
     * @param  callable(SourceRecord): void  $mutator
     */
    private function mutateIntake(SourceRecord $record, callable $mutator): SourceRecord
    {
        return DB::transaction(function () use ($record, $mutator): SourceRecord {
            $locked = SourceRecord::withoutWorkspaceScope()
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->product_id !== null || $locked->product_variant_id !== null) {
                throw new OdooIntakeAlreadyProcessedException;
            }

            $mutator($locked);
            $locked->save();

            return $locked->fresh();
        });
    }
}
