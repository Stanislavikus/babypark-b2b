<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceRecordIntakeState;
use App\Enums\SourceRecordState;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\MasterProductDraftCreator;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeAlreadyProcessedException;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeValidationException;
use App\Services\Sources\Records\SourceRecordConflictDetector;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

final class OdooIntakeQueueService
{
    public const int BULK_LIMIT = 100;

    public function __construct(
        private readonly OdooIntakeQueueQuery $queueQuery,
        private readonly MasterProductDraftCreator $draftCreator,
        private readonly SourceRecordConflictDetector $conflictDetector,
        private readonly OdooConnectorAccess $access,
        private readonly OdooTemplateInitialPriceApplicator $initialPriceApplicator,
    ) {}

    public function dismiss(User $user, Workspace $workspace, DataSource $dataSource, SourceRecord $record, ?string $reason = null): SourceRecord
    {
        $this->access->assertCanManage($user, $workspace);
        $this->access->assertRecordInScope($workspace, $dataSource, $record);

        return $this->mutateIntake($record, function (SourceRecord $locked) use ($reason): void {
            $locked->intake_state = SourceRecordIntakeState::Dismissed;
            $snapshot = is_array($locked->source_snapshot) ? $locked->source_snapshot : [];
            if ($reason !== null && $reason !== '') {
                $snapshot['dismiss_reason'] = $reason;
            }
            $locked->source_snapshot = $snapshot;
        });
    }

    public function restoreToQueue(User $user, Workspace $workspace, DataSource $dataSource, SourceRecord $record): SourceRecord
    {
        $this->access->assertCanManage($user, $workspace);
        $this->access->assertRecordInScope($workspace, $dataSource, $record);

        return $this->mutateIntake($record, function (SourceRecord $locked): void {
            $locked->intake_state = SourceRecordIntakeState::Queued;
        });
    }

    public function addBaselineToQueue(User $user, Workspace $workspace, DataSource $dataSource, SourceRecord $record): SourceRecord
    {
        $this->access->assertCanManage($user, $workspace);
        $this->access->assertRecordInScope($workspace, $dataSource, $record);

        return $this->mutateIntake($record, function (SourceRecord $locked): void {
            if ($locked->intake_state !== SourceRecordIntakeState::Baseline) {
                throw new OdooIntakeValidationException(__('odoo.intake.errors.not_baseline'));
            }

            $locked->intake_state = SourceRecordIntakeState::Queued;
        });
    }

    /**
     * @param  list<string>  $recordIds
     */
    public function bulkAddBaselineToQueue(User $user, Workspace $workspace, DataSource $dataSource, array $recordIds): int
    {
        $this->access->assertCanManage($user, $workspace);

        $added = 0;

        foreach ($recordIds as $id) {
            $record = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('data_source_id', $dataSource->id)
                ->whereKey($id)
                ->first();

            if ($record === null) {
                continue;
            }

            try {
                $this->addBaselineToQueue($user, $workspace, $dataSource, $record);
                $added++;
            } catch (OdooIntakeAlreadyProcessedException) {
                continue;
            }
        }

        return $added;
    }

    /**
     * @param  array{name: string, sku?: ?string, barcode_ean?: ?string, category_id?: ?string}  $input
     */
    public function createCard(User $user, Workspace $workspace, DataSource $dataSource, SourceRecord $record, array $input): Product
    {
        $this->access->assertCanManage($user, $workspace);
        $this->access->assertRecordInScope($workspace, $dataSource, $record);

        if ($record->external_model !== OdooProductReader::SCOPE_TEMPLATE) {
            throw new InvalidArgumentException('Only template rows can create cards.');
        }

        $variantCountHint = (int) ($record->source_snapshot['variant_count'] ?? 1);
        $variantRowsHint = $variantCountHint > 1 ? $this->queueQuery->variantRowsForTemplate($record) : [];

        try {
            $product = DB::transaction(function () use ($workspace, $dataSource, $record, $input, $variantCountHint, $variantRowsHint): Product {
                $locked = $this->lockMutableRow($record);
                $this->assertTemplateCreatesCard($locked, $variantCountHint, $variantRowsHint);

                $variantCount = (int) ($locked->source_snapshot['variant_count'] ?? 1);
                $variantRows = $variantCount > 1 ? $this->queueQuery->variantRowsForTemplate($locked) : [];

                if ($variantCount > 1) {
                    $this->assertFamilyReadyForCreate($variantRows, $variantCount);
                }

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
                    'sku' => $input['sku'] ?? ($variantCount === 1 ? $locked->sku : null),
                    'barcode_ean' => $input['barcode_ean'] ?? ($variantCount === 1 ? $locked->barcode : null),
                    'category_id' => $input['category_id'] ?? null,
                ];

                if ($variantsPayload === []) {
                    $product = $this->draftCreator->create($workspace, $productInput);
                    $variant = $product->variants()->first();

                    if ($variant instanceof ProductVariant) {
                        $this->linkTemplateWithSingleVariant($locked, $product, $variant);
                    }
                } else {
                    $created = $this->draftCreator->createWithVariants($workspace, $productInput, $variantsPayload);
                    $product = $created['product'];
                    $createdVariants = $created['variants'];

                    foreach ($variantRows as $index => $variantRecord) {
                        $variantRow = SourceRecord::withoutWorkspaceScope()
                            ->whereKey($variantRecord->id)
                            ->lockForUpdate()
                            ->firstOrFail();

                        $variant = $createdVariants[$index] ?? null;

                        if (! $variant instanceof ProductVariant) {
                            throw new OdooIntakeValidationException(__('odoo.intake.errors.variant_link_failed'));
                        }

                        $this->linkVariantOnlyRecord($variantRow, $variant);
                    }
                }

                $product->forceFill([
                    'data_source_id' => $dataSource->id,
                ])->save();

                $this->linkTemplate($locked, $product);

                return $product->fresh(['variants']);
            });
        } catch (UniqueConstraintViolationException) {
            throw new OdooIntakeValidationException(__('odoo.intake.errors.already_linked'));
        }

        $this->reapplyConflictsForRecord($workspace, $dataSource, $record);

        try {
            $snapshot = $record->fresh()?->source_snapshot;
            $this->initialPriceApplicator->applyFromTemplateSnapshot(
                $user,
                $workspace,
                $product,
                is_array($snapshot) ? $snapshot : [],
            );
        } catch (\Throwable $exception) {
            Log::warning('Odoo initial list_price apply failed after card create', [
                'product_id' => $product->id,
                'source_record_id' => $record->id,
                'exception' => $exception::class,
            ]);
        }

        return $product;
    }

    public function linkToProduct(
        User $user,
        Workspace $workspace,
        DataSource $dataSource,
        SourceRecord $record,
        Product $product,
        ?ProductVariant $variant = null,
    ): void {
        $this->access->assertCanManage($user, $workspace);
        $this->access->assertRecordInScope($workspace, $dataSource, $record);
        $this->access->assertProductInWorkspace($workspace, $product);

        if ($variant !== null) {
            $this->access->assertVariantInWorkspace($workspace, $variant);

            if ((string) $variant->product_id !== (string) $product->id) {
                throw new OdooIntakeValidationException(__('odoo.intake.errors.variant_required'));
            }
        }

        try {
            DB::transaction(function () use ($workspace, $dataSource, $record, $product, $variant): void {
                $locked = $this->lockMutableRow($record);
                $this->assertLinkAllowed($locked);

                if ($locked->external_model === OdooProductReader::SCOPE_TEMPLATE) {
                    $variantCount = (int) ($locked->source_snapshot['variant_count'] ?? 1);

                    if ($variantCount > 1 && $variant !== null) {
                        throw new OdooIntakeValidationException(__('odoo.intake.errors.link_template_only_for_family'));
                    }

                    $this->assertPlatformTargetAvailable($workspace, $dataSource, $locked, (string) $product->id, null);

                    $locked->product_id = $product->id;
                    $locked->save();

                    if ($variantCount === 1) {
                        $targetVariant = $this->resolveSingleTemplateVariant($product, $variant);
                        $this->assertPlatformTargetAvailable($workspace, $dataSource, $locked, null, (string) $targetVariant->id);
                        $this->linkTemplateWithSingleVariant($locked, $product, $targetVariant);
                    }

                    return;
                }

                if ($variant === null) {
                    throw new OdooIntakeValidationException(__('odoo.intake.errors.variant_required'));
                }

                $this->assertPlatformTargetAvailable($workspace, $dataSource, $locked, null, (string) $variant->id);
                $this->linkVariantOnlyRecord($locked, $variant);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new OdooIntakeValidationException(__('odoo.intake.errors.already_linked'));
        } catch (QueryException $exception) {
            $translated = self::translateConcurrencyException($exception);

            if ($translated !== null) {
                throw $translated;
            }

            throw $exception;
        }

        $this->reapplyConflictsForRecord($workspace, $dataSource, $record);
    }

    public static function translateConcurrencyException(QueryException $exception): ?OdooIntakeValidationException
    {
        if ((int) ($exception->errorInfo[1] ?? 0) === 1213) {
            return new OdooIntakeValidationException(__('odoo.intake.errors.concurrent_retry'));
        }

        return null;
    }

    /**
     * @param  list<string>  $recordIds
     * @return array{created: int, skipped: int, failed: int, errors: list<string>}
     */
    public function bulkCreateCards(
        User $user,
        Workspace $workspace,
        DataSource $dataSource,
        array $recordIds,
        array $inputByRecordId,
    ): array {
        $this->access->assertCanManage($user, $workspace);

        $ids = array_values(array_unique(array_filter($recordIds, static fn ($id): bool => is_string($id) && $id !== '')));

        if (count($ids) > self::BULK_LIMIT) {
            throw new OdooIntakeValidationException(__('odoo.intake.errors.bulk_limit', ['limit' => self::BULK_LIMIT]));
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
                $this->createCard($user, $workspace, $dataSource, $record, $input);
                $created++;
            } catch (OdooIntakeAlreadyProcessedException) {
                $skipped++;
            } catch (OdooIntakeValidationException $exception) {
                $skipped++;
                if (count($errors) < 5) {
                    $errors[] = $exception->getMessage();
                }
            } catch (\Throwable $exception) {
                report($exception);
                $failed++;
                if (count($errors) < 5) {
                    $errors[] = __('odoo.errors.unexpected');
                }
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

    private function lockMutableRow(SourceRecord $record): SourceRecord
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

    /**
     * @param  list<SourceRecord>  $variantRows
     */
    private function assertFamilyReadyForCreate(array $variantRows, int $variantCount): void
    {
        if (count($variantRows) !== $variantCount) {
            throw new OdooIntakeValidationException(__('odoo.intake.errors.family_variants_incomplete'));
        }

        $issues = [];

        foreach ($variantRows as $variantRecord) {
            if ($variantRecord->conflict_code !== null) {
                $issues[] = (string) ($variantRecord->sku ?? $variantRecord->external_id);
            }

            if ($variantRecord->sku === null || $variantRecord->sku === '') {
                $issues[] = (string) $variantRecord->external_id;
            }
        }

        if ($issues !== []) {
            throw new OdooIntakeValidationException(__('odoo.intake.errors.family_variant_issues', [
                'list' => implode(', ', array_unique($issues)),
            ]));
        }
    }

    /**
     * @param  list<SourceRecord>  $variantRowsHint
     */
    private function assertTemplateCreatesCard(SourceRecord $locked, int $variantCountHint, array $variantRowsHint): void
    {
        if ($locked->intake_state !== SourceRecordIntakeState::Queued) {
            throw new OdooIntakeValidationException(__('odoo.intake.errors.not_queued'));
        }

        if ($locked->conflict_code !== null) {
            throw new OdooIntakeValidationException(__('odoo.intake.errors.conflict_blocks_create'));
        }

        if ($this->isArchivedInOdoo($locked)) {
            throw new OdooIntakeValidationException(__('odoo.intake.errors.archived_in_odoo'));
        }

        if ($variantCountHint > 1) {
            $this->assertFamilyReadyForCreate($variantRowsHint, $variantCountHint);
        }
    }

    private function assertLinkAllowed(SourceRecord $locked): void
    {
        if ($this->isArchivedInOdoo($locked)) {
            throw new OdooIntakeValidationException(__('odoo.intake.errors.archived_in_odoo'));
        }
    }

    private function isArchivedInOdoo(SourceRecord $record): bool
    {
        if ($record->source_state === SourceRecordState::Missing || $record->source_state === SourceRecordState::Archived) {
            return true;
        }

        $active = $record->source_snapshot['active'] ?? true;

        return $active === false;
    }

    private function resolveSingleTemplateVariant(Product $product, ?ProductVariant $variant): ProductVariant
    {
        $variants = $product->variants()->get();

        if ($variant !== null) {
            return $variant;
        }

        if ($variants->count() === 1) {
            $only = $variants->first();

            if ($only instanceof ProductVariant) {
                return $only;
            }
        }

        throw new OdooIntakeValidationException(__('odoo.intake.errors.variant_required'));
    }

    private function assertPlatformTargetAvailable(
        Workspace $workspace,
        DataSource $dataSource,
        SourceRecord $excluding,
        ?string $productId,
        ?string $productVariantId,
    ): void {
        $base = SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('data_source_id', $dataSource->id)
            ->where('id', '!=', $excluding->id)
            ->where('external_model', $excluding->external_model)
            ->lockForUpdate();

        if ($productId !== null && (clone $base)->where('product_id', $productId)->exists()) {
            throw new OdooIntakeValidationException(__('odoo.intake.errors.already_linked'));
        }

        if ($productVariantId !== null && (clone $base)->where('product_variant_id', $productVariantId)->exists()) {
            throw new OdooIntakeValidationException(__('odoo.intake.errors.already_linked'));
        }
    }

    private function reapplyConflictsForRecord(Workspace $workspace, DataSource $dataSource, SourceRecord $record): void
    {
        $fresh = SourceRecord::withoutWorkspaceScope()->whereKey($record->id)->first();

        if ($fresh === null) {
            return;
        }

        $skus = array_filter([$fresh->sku]);
        $barcodes = array_filter([$fresh->barcode]);

        if ($fresh->product_id !== null) {
            $product = Product::withoutWorkspaceScope()->find($fresh->product_id);

            if ($product !== null) {
                if ($product->sku) {
                    $skus[] = $product->sku;
                }

                if ($product->barcode_ean) {
                    $barcodes[] = $product->barcode_ean;
                }

                foreach ($product->variants as $variant) {
                    if ($variant->sku) {
                        $skus[] = $variant->sku;
                    }

                    if ($variant->barcode_ean) {
                        $barcodes[] = $variant->barcode_ean;
                    }
                }
            }
        }

        $this->conflictDetector->reapplyPeersForIdentifierKeys(
            (string) $workspace->id,
            (string) $dataSource->id,
            $fresh->external_model,
            (string) $fresh->id,
            array_values($skus),
            array_values($barcodes),
        );

        if ($fresh->external_model === OdooProductReader::SCOPE_TEMPLATE) {
            foreach ($this->queueQuery->variantRowsForTemplate($fresh) as $variantRow) {
                $this->conflictDetector->reapplyPeersForIdentifierKeys(
                    (string) $workspace->id,
                    (string) $dataSource->id,
                    OdooProductReader::SCOPE_VARIANT,
                    (string) $variantRow->id,
                    array_filter([$variantRow->sku]),
                    array_filter([$variantRow->barcode]),
                );
            }
        }
    }

    private function linkTemplate(SourceRecord $template, Product $product): void
    {
        $template->product_id = $product->id;
        $template->save();
    }

    private function linkVariantOnlyRecord(SourceRecord $record, ProductVariant $variant): void
    {
        if ($record->external_model !== OdooProductReader::SCOPE_VARIANT) {
            throw new InvalidArgumentException('Expected a product.product source row.');
        }

        $record->product_variant_id = $variant->id;
        $record->save();
    }

    private function linkTemplateWithSingleVariant(SourceRecord $record, Product $product, ProductVariant $variant): void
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
            $locked = $this->lockMutableRow($record);

            $mutator($locked);
            $locked->save();

            return $locked->fresh();
        });
    }
}
