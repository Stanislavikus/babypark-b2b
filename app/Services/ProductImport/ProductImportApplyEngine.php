<?php

namespace App\Services\ProductImport;

use App\Enums\AttributeDataType;
use App\Enums\FieldObjectType;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\Attributes\CharacteristicRegister;
use App\Services\Ai\Attributes\ValueMatcher;
use App\Services\Catalog\MasterProductDraftCreator;
use App\Services\Fields\Exceptions\FieldBindingArchivedException;
use App\Services\Fields\Exceptions\FieldBindingNotFoundException;
use App\Services\Fields\Exceptions\FieldBindingObjectTypeMismatchException;
use App\Services\Fields\Exceptions\FieldBindingStorageTypeMismatchException;
use App\Services\Fields\Exceptions\FieldBindingWorkspaceMismatchException;
use App\Services\Fields\Exceptions\FieldDefinitionArchivedException;
use App\Services\Fields\Exceptions\FieldDefinitionNotFoundException;
use App\Services\Fields\Exceptions\FieldDefinitionWorkspaceMismatchException;
use App\Services\Fields\Exceptions\InvalidFieldValuePayloadException;
use App\Services\Fields\Exceptions\InvalidSelectOptionException;
use App\Services\Fields\Exceptions\LocalizationContractViolationException;
use App\Services\Fields\Exceptions\MultiValueNotSupportedException;
use App\Services\Fields\Exceptions\TargetNotFoundException;
use App\Services\Fields\Exceptions\TargetWorkspaceMismatchException;
use App\Services\Fields\Exceptions\UnsupportedFieldDataTypeException;
use App\Services\Fields\Exceptions\UnsupportedFieldObjectTypeException;
use App\Services\Fields\Exceptions\UnsupportedFieldValidationRulesException;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ProductImportApplyEngine
{
    public function __construct(
        private readonly MasterProductDraftCreator $draftCreator,
        private readonly GovernedDynamicFieldValueWriter $dynamicFieldWriter,
        private readonly CharacteristicRegister $characteristics,
        private readonly ValueMatcher $matcher,
    ) {}

    /**
     * @param  iterable<int, array{source_row: int, error_count: int, fields: array<string, mixed>}>  $rows
     */
    public function plan(ProductImportApplyContext $context, iterable $rows): ProductImportApplyPlan
    {
        $willCreate = 0;
        $willFill = 0;
        $skipErrors = 0;
        $skipNoSku = 0;
        $skipSkuExists = 0;
        $skipFileDuplicate = 0;
        $brandUnresolved = 0;
        $categoryUnresolved = 0;
        $seenSkus = [];

        foreach ($rows as $row) {
            $decision = $this->classifyRow($context, $row, $seenSkus);
            match ($decision['kind']) {
                'create' => $willCreate++,
                'fill' => $willFill++,
                'skip_errors' => $skipErrors++,
                'skip_no_sku' => $skipNoSku++,
                'skip_sku_exists' => $skipSkuExists++,
                'skip_file_duplicate' => $skipFileDuplicate++,
                default => null,
            };

            if ($decision['kind'] === 'create') {
                if ($decision['brand_unresolved']) {
                    $brandUnresolved++;
                }
                if ($decision['category_unresolved']) {
                    $categoryUnresolved++;
                }
                $seenSkus[mb_strtolower((string) $decision['sku'])] = (int) $row['source_row'];
            }
        }

        return new ProductImportApplyPlan(
            willCreate: $willCreate,
            skipErrors: $skipErrors,
            skipNoSku: $skipNoSku,
            skipSkuExists: $skipSkuExists,
            skipFileDuplicate: $skipFileDuplicate,
            brandUnresolved: $brandUnresolved,
            categoryUnresolved: $categoryUnresolved,
            notAppliedFieldCodes: array_values(array_keys($context->notAppliedFieldCodes())),
            willFill: $willFill,
        );
    }

    /**
     * @param  iterable<int, array{source_row: int, error_count: int, fields: array<string, mixed>}>  $rows
     * @return \Generator<int, ProductImportApplyRowOutcome>
     */
    public function apply(
        Workspace $workspace,
        ProductImportApplyContext $context,
        iterable $rows,
        ?callable $afterEach = null,
    ): \Generator {
        $seenSkus = [];

        foreach ($rows as $row) {
            $outcome = $this->applySingleRow($workspace, $context, $row, $seenSkus);
            if ($outcome->result !== ProductImportApplyRowOutcome::RESULT_SKIPPED
                && $outcome->sku !== null
                && $outcome->sku !== ''
                && in_array($outcome->result, [
                    ProductImportApplyRowOutcome::RESULT_CREATED,
                    ProductImportApplyRowOutcome::RESULT_CREATED_WITH_WARNINGS,
                ], true)) {
                $seenSkus[mb_strtolower($outcome->sku)] = $row['source_row'];
            }

            if ($afterEach !== null) {
                $afterEach($outcome);
            }

            yield $outcome;
        }
    }

    /**
     * @param  array{source_row: int, error_count: int, fields: array<string, mixed>}  $row
     * @param  array<string, int>  $seenSkus
     */
    public function applySingleRow(
        Workspace $workspace,
        ProductImportApplyContext $context,
        array $row,
        array &$seenSkus,
        ?User $actor = null,
        string $file = '',
    ): ProductImportApplyRowOutcome {
        $decision = $this->classifyRow($context, $row, $seenSkus);
        $sourceRow = (int) $row['source_row'];
        $fields = $row['fields'];

        if ($decision['kind'] === 'fill' && $actor !== null) {
            return $this->fill($actor, $workspace, $context, $sourceRow, $decision['product'], $fields, $file);
        }

        if ($decision['kind'] !== 'create') {
            return new ProductImportApplyRowOutcome(
                sourceRow: $sourceRow,
                sku: $this->stringField($fields, 'sku'),
                result: ProductImportApplyRowOutcome::RESULT_SKIPPED,
                reason: match ($decision['kind']) {
                    'skip_errors' => __('product_import.apply.reason.errors'),
                    'skip_no_sku' => __('product_import.apply.reason.no_sku'),
                    'fill', 'skip_sku_exists' => __('product_import.apply.reason.sku_exists'),
                    'skip_file_duplicate' => __('product_import.apply.reason.file_duplicate', ['row' => $decision['first_row']]),
                    'skip_several' => __('product_import.apply.reason.several'),
                    'skip_unit_mismatch' => __('product_import.apply.reason.unit_mismatch'),
                    default => __('product_import.apply.reason.unknown'),
                },
            );
        }

        $warnings = [];
        $sku = (string) $decision['sku'];
        [$brandId, $brandUnresolved] = $context->resolveBrandId($this->stringField($fields, 'brand'));
        if ($brandUnresolved) {
            $warnings[] = __('product_import.apply.warning.brand', ['value' => (string) $fields['brand']]);
        }

        [$categoryId, $categoryUnresolved] = $context->resolveCategoryId($this->stringField($fields, 'category'));
        if ($categoryUnresolved) {
            $warnings[] = __('product_import.apply.warning.category', ['value' => (string) $fields['category']]);
        }

        $creatorInput = $this->creatorPayload($fields, $brandId, $categoryId);
        $dynamicValues = $this->dynamicPayload($context, $fields);

        try {
            $product = DB::transaction(function () use ($workspace, $creatorInput, $dynamicValues, &$warnings): Product {
                $created = $this->draftCreator->create($workspace, $creatorInput);
                $this->writeDynamicValues($workspace, $created, $dynamicValues, $warnings);

                return $created;
            });
            $context->registerSku($sku);
        } catch (Throwable $exception) {
            Log::warning('product_import.apply_row_failed', [
                'workspace_id' => (string) $workspace->id,
                'source_row' => $sourceRow,
                'sku' => $sku,
                'exception' => $exception,
            ]);

            return new ProductImportApplyRowOutcome(
                sourceRow: $sourceRow,
                sku: $sku,
                result: ProductImportApplyRowOutcome::RESULT_SKIPPED,
                reason: __('product_import.apply.reason.create_failed'),
            );
        }

        $result = $warnings === []
            ? ProductImportApplyRowOutcome::RESULT_CREATED
            : ProductImportApplyRowOutcome::RESULT_CREATED_WITH_WARNINGS;

        return new ProductImportApplyRowOutcome(
            sourceRow: $sourceRow,
            sku: $sku,
            result: $result,
            reason: $warnings === [] ? '' : implode(' | ', $warnings),
            warnings: $warnings,
            productId: (int) $product->id,
        );
    }

    /**
     * The product is in the catalogue: only its empty characteristics are filled, with the file as their source.
     *
     * @param  array<string, mixed>  $fields
     */
    private function fill(User $actor, Workspace $workspace, ProductImportApplyContext $context, int $sourceRow, int $productId, array $fields, string $file): ProductImportApplyRowOutcome
    {
        $values = [];
        foreach ($this->dynamicPayload($context, $fields) as $item) {
            $values[$item['code']] = is_bool($item['value']) ? ($item['value'] ? '1' : '0') : (string) $item['value'];
        }
        $done = $this->characteristics->fillFromFile($actor, $workspace, $productId, $values, $file.', '.$sourceRow);
        $notes = array_values(array_filter([
            $done['filled'] === [] ? '' : __('product_import.apply.fill.filled', ['fields' => implode(', ', $done['filled'])]),
            $done['different'] === [] ? '' : __('product_import.apply.fill.different', ['fields' => implode(', ', $done['different'])]),
            $done['unknown'] === [] ? '' : __('product_import.apply.fill.unknown', ['fields' => implode(', ', $done['unknown'])]),
        ]));

        return new ProductImportApplyRowOutcome(
            sourceRow: $sourceRow,
            sku: $this->stringField($fields, 'sku'),
            result: $done['filled'] === [] ? ProductImportApplyRowOutcome::RESULT_SKIPPED : ProductImportApplyRowOutcome::RESULT_FILLED,
            reason: $notes === [] ? __('product_import.apply.fill.nothing') : implode(' | ', $notes),
            productId: $productId,
            filled: count($done['filled']),
        );
    }

    /**
     * @param  array{source_row: int, error_count: int, fields: array<string, mixed>}  $row
     * @param  array<string, int>  $seenSkus
     * @return array{kind: string, product?: int, sku?: string, first_row?: int, brand_unresolved?: bool, category_unresolved?: bool}
     */
    private function classifyRow(ProductImportApplyContext $context, array $row, array $seenSkus): array
    {
        if (($row['error_count'] ?? 0) > 0) {
            return ['kind' => 'skip_errors'];
        }

        $unitMismatchCodes = $row['unit_mismatch_codes'] ?? [];
        if (is_array($unitMismatchCodes) && $unitMismatchCodes !== []) {
            return ['kind' => 'skip_unit_mismatch'];
        }

        $sku = trim((string) ($row['fields']['sku'] ?? ''));
        $existing = $context->existingProduct($sku, $this->stringField($row['fields'], 'gtin'));
        if ($existing === false) {
            return ['kind' => 'skip_several'];
        }
        if ($existing !== null) {
            return $this->dynamicPayload($context, $row['fields']) === [] ? ['kind' => 'skip_sku_exists'] : ['kind' => 'fill', 'product' => $existing];
        }

        if ($sku === '') {
            return ['kind' => 'skip_no_sku'];
        }

        if ($context->skuExists($sku)) {
            return ['kind' => 'skip_sku_exists'];
        }

        $skuKey = mb_strtolower($sku);
        if (isset($seenSkus[$skuKey])) {
            return ['kind' => 'skip_file_duplicate', 'first_row' => $seenSkus[$skuKey]];
        }

        $brandRaw = $this->stringField($row['fields'], 'brand');
        [, $brandUnresolved] = $context->resolveBrandId($brandRaw);
        $categoryRaw = $this->stringField($row['fields'], 'category');
        [, $categoryUnresolved] = $context->resolveCategoryId($categoryRaw);

        return [
            'kind' => 'create',
            'sku' => $sku,
            'brand_unresolved' => $brandRaw !== null && $brandRaw !== '' && $brandUnresolved,
            'category_unresolved' => $categoryRaw !== null && $categoryRaw !== '' && $categoryUnresolved,
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function creatorPayload(array $fields, ?string $brandId, ?int $categoryId): array
    {
        $payload = [
            'name' => trim((string) ($fields['name'] ?? '')),
            'sku' => trim((string) ($fields['sku'] ?? '')),
            'barcode_ean' => $this->stringField($fields, 'gtin'),
            'brand_id' => $brandId,
            'category_id' => $categoryId,
            'merchant_type' => $this->stringField($fields, 'merchant_type'),
            'description' => $this->stringField($fields, 'description'),
            'url' => $this->stringField($fields, 'url'),
            'net_weight' => $fields['net_weight'] ?? null,
            'gross_weight' => $fields['gross_weight'] ?? null,
            'width_mm' => $this->intOrNull($fields['width_mm'] ?? null),
            'height_mm' => $this->intOrNull($fields['height_mm'] ?? null),
            'depth_mm' => $this->intOrNull($fields['depth_mm'] ?? null),
            'volume_m3' => $fields['volume_m3'] ?? null,
            'package_quantity' => $this->intOrNull($fields['package_quantity'] ?? null),
            'package_type' => $this->stringField($fields, 'package_type'),
            'units_per_box' => $this->intOrNull($fields['units_per_box'] ?? null),
            'boxes_per_pallet' => $this->intOrNull($fields['boxes_per_pallet'] ?? null),
            'lead_time_days' => $this->intOrNull($fields['lead_time_days'] ?? null),
        ];

        return array_filter(
            $payload,
            static fn (mixed $value): bool => $value !== null && $value !== '',
        ) + ['name' => $payload['name'], 'sku' => $payload['sku']];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return list<array{code: string, binding_id: string, object_type: string, value: mixed, definition: FieldDefinition}>
     */
    private function dynamicPayload(ProductImportApplyContext $context, array $fields): array
    {
        $items = [];
        foreach ($fields as $code => $value) {
            if (! is_string($code) || $value === null || $value === '') {
                continue;
            }

            $binding = $context->dynamicBindingForCode($code);
            if ($binding === null) {
                continue;
            }

            $items[] = [
                'code' => $code,
                'binding_id' => $binding['binding_id'],
                'object_type' => $binding['object_type'],
                'value' => $value,
                'definition' => $binding['definition'],
            ];
        }

        return $items;
    }

    /**
     * The code of an option a file names by its words, in any language of the field; null when the field is no list or no option fits.
     *
     * @param  array{definition: FieldDefinition, value: mixed}  $item
     * @return string|list<string>|null
     */
    private function ofList(array $item): string|array|null
    {
        $type = $item['definition']->data_type;
        $code = in_array($type, [AttributeDataType::Select, AttributeDataType::MultiSelect], true) ? $this->matcher->matchAnyLanguage($item['definition'], (string) $item['value']) : null;

        return $code === null || $type === AttributeDataType::Select ? $code : (str_starts_with($code, '[') ? json_decode($code, true) : [$code]);
    }

    /**
     * @param  list<array{code: string, binding_id: string, object_type: string, value: mixed, definition: FieldDefinition}>  $dynamicValues
     * @param  list<string>  $warnings
     */
    private function writeDynamicValues(Workspace $workspace, Product $product, array $dynamicValues, array &$warnings): void
    {
        $variant = $product->variants()->first();

        foreach ($dynamicValues as $item) {
            $targetType = match ($item['object_type']) {
                'product_variant' => FieldObjectType::ProductVariant,
                default => FieldObjectType::Product,
            };
            $targetId = $targetType === FieldObjectType::ProductVariant
                ? (int) ($variant?->id ?? 0)
                : (int) $product->id;

            if ($targetId < 1) {
                $warnings[] = __('product_import.apply.warning.dynamic_target', ['field' => $item['code']]);

                continue;
            }

            try {
                $this->dynamicFieldWriter->set(
                    (string) $workspace->id,
                    $targetType,
                    $targetId,
                    $item['binding_id'],
                    $this->ofList($item) ?? $item['value'],
                );
            } catch (
                InvalidSelectOptionException|
                InvalidFieldValuePayloadException|
                UnsupportedFieldDataTypeException|
                MultiValueNotSupportedException|
                LocalizationContractViolationException|
                UnsupportedFieldValidationRulesException
            ) {
                $warnings[] = __('product_import.apply.warning.dynamic_value', ['field' => $item['code']]);
            } catch (
                FieldBindingNotFoundException|
                FieldBindingArchivedException|
                FieldBindingWorkspaceMismatchException|
                FieldBindingObjectTypeMismatchException|
                FieldBindingStorageTypeMismatchException|
                FieldDefinitionNotFoundException|
                FieldDefinitionArchivedException|
                FieldDefinitionWorkspaceMismatchException|
                TargetNotFoundException|
                TargetWorkspaceMismatchException|
                UnsupportedFieldObjectTypeException
            ) {
                $warnings[] = __('product_import.apply.warning.dynamic_binding', ['field' => $item['code']]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function stringField(array $fields, string $code): ?string
    {
        if (! array_key_exists($code, $fields)) {
            return null;
        }

        $value = $fields[$code];
        if (! is_scalar($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function intOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) round($value);
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) round((float) $value);
        }

        return null;
    }
}
