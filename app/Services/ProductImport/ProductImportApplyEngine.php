<?php

namespace App\Services\ProductImport;

use App\Enums\AttributeDataType;
use App\Enums\FieldObjectType;
use App\Enums\LocalizedValueOrigin;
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
use App\Services\Localization\LocalizedWriteContext;
use Illuminate\Auth\Access\AuthorizationException;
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
    public function plan(ProductImportApplyContext $context, iterable $rows, string $file = ''): ProductImportApplyPlan
    {
        $counts = ['create' => 0, 'skip_errors' => 0, 'skip_no_sku' => 0, 'skip_sku_exists' => 0, 'skip_file_duplicate' => 0, 'skip_uncertain' => 0];
        $brandUnresolved = $categoryUnresolved = $held = $questions = 0;
        $seenSkus = $claimed = $seen = [];

        foreach ($rows as $row) {
            $decision = $this->classifyRow($context, $row, $seenSkus);
            if (isset($counts[$decision['kind']])) {
                $counts[$decision['kind']]++;
            }
            if ($decision['kind'] === 'create') {
                $brandUnresolved += (int) $decision['brand_unresolved'];
                $categoryUnresolved += (int) $decision['category_unresolved'];
                $seenSkus[mb_strtolower((string) $decision['sku'])] = (int) $row['source_row'];
            }
            if (isset($decision['product'])) {
                $seen[(int) $row['source_row']] = [$decision['product'], $context->identityOf($decision['product'])];
                $held += count($this->heldOf($context, $row));
                foreach ($this->claimRow($context, $decision['product'], $row) as $code => $definition) {
                    $claimed[$decision['product']][$code] = $definition;
                }
            }
        }

        $willFill = $foreign = 0;
        $open = $this->characteristics->openOf($context->workspace, array_map(array_keys(...), $claimed), $file);
        foreach ($claimed as $productId => $fields) {
            $foreign += count($open[$productId]['foreign'] ?? []);
            $fields = array_intersect_key($fields, array_flip($open[$productId]['open'] ?? []));
            $clear = array_filter($fields, static fn (string $code): bool => $context->conflict($productId, $code) === null, ARRAY_FILTER_USE_KEY);
            $asked = count(array_filter($clear, static fn (FieldDefinition $definition): bool => $definition->is_safety));
            $held += count($fields) - count($clear);
            $questions += $asked;
            $willFill += (int) (count($clear) > $asked);
            $counts['skip_sku_exists'] += (int) ($fields === []);
        }

        return new ProductImportApplyPlan(
            willCreate: $counts['create'],
            skipErrors: $counts['skip_errors'],
            skipNoSku: $counts['skip_no_sku'],
            skipSkuExists: $counts['skip_sku_exists'],
            skipFileDuplicate: $counts['skip_file_duplicate'],
            brandUnresolved: $brandUnresolved,
            categoryUnresolved: $categoryUnresolved,
            notAppliedFieldCodes: array_values(array_keys($context->notAppliedFieldCodes())),
            willFill: $willFill,
            skipUncertain: $counts['skip_uncertain'],
            heldValues: $held,
            questions: $questions,
            foreign: $foreign,
            seen: ['fields' => $context->fieldStamps(), 'rows' => $seen],
        );
    }

    /**
     * Learns what all rows of the file say about products that are there, before the first value is written: the order of the rows
     * must not decide which value wins.
     *
     * @param  iterable<int, array{source_row: int, error_count: int, fields: array<string, mixed>}>  $rows
     */
    public function learn(ProductImportApplyContext $context, iterable $rows): void
    {
        foreach ($rows as $row) {
            $productId = $context->match($this->stringField($row['fields'], 'sku'), $this->stringField($row['fields'], 'gtin'))['product'];
            if ($productId !== null) {
                $this->claimRow($context, $productId, $row);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, FieldDefinition>
     */
    private function claimRow(ProductImportApplyContext $context, int $productId, array $row): array
    {
        $claimed = [];
        foreach ($this->dynamicPayload($context, $row['fields']) as $item) {
            $option = $this->ofList($item);
            $context->claim($productId, $item['code'], is_array($option) ? implode('|', $option) : ProductImportFieldCoercion::same($option ?? $item['value']), (int) $row['source_row']);
            $claimed[$item['code']] = $item['definition'];
        }

        return $claimed;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, string> characteristics of the row that could not be read => why
     */
    private function heldOf(ProductImportApplyContext $context, array $row): array
    {
        return array_filter($row['held'] ?? [], static fn (string $code): bool => $context->dynamicBindingForCode($code) !== null, ARRAY_FILTER_USE_KEY);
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
        bool $createsNew = true,
    ): ProductImportApplyRowOutcome {
        $decision = $this->classifyRow($context, $row, $seenSkus);
        $sourceRow = (int) $row['source_row'];
        $fields = $row['fields'];

        if (in_array($decision['kind'], ['fill', 'create'], true) && ! $context->isAsPlanned($sourceRow, $decision['product'] ?? null)) {
            $decision = ['kind' => 'skip_changed'];
        } elseif ($decision['kind'] === 'create' && ! $createsNew) {
            $decision = ['kind' => 'skip_new'];
        }

        if ($decision['kind'] === 'fill' && $actor !== null) {
            return $this->fill($actor, $workspace, $context, $decision['product'], $row, $file);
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
                    'skip_uncertain' => __('product_import.apply.reason.'.$decision['reason']),
                    'skip_changed' => __('product_import.apply.reason.changed'),
                    'skip_new' => __('product_import.apply.reason.new'),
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
        $safety = $actor === null ? [] : array_filter($dynamicValues, static fn (array $item): bool => (bool) $item['definition']->is_safety);

        try {
            $product = LocalizedWriteContext::withOrigin(LocalizedValueOrigin::Import, fn (): Product => DB::transaction(function () use ($workspace, $creatorInput, $dynamicValues, $safety, $actor, $file, $sourceRow, &$warnings): Product {
                $created = $this->draftCreator->create($workspace, $creatorInput);
                $this->writeDynamicValues($workspace, $created, array_diff_key($dynamicValues, $safety), $warnings);
                $asked = $safety === [] ? [] : $this->characteristics->askFromFile($actor, $workspace, (int) $created->id, $this->given($safety), $file.', '.$sourceRow);
                if ($asked !== []) {
                    $warnings[] = __('product_import.apply.fill.asked', ['fields' => implode(', ', $asked)]);
                }

                return $created;
            }));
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
     * The product is in the catalogue: only its empty characteristics are filled, with the file as their source. One value nobody can be
     * sure of does not stop the others.
     *
     * @param  array<string, mixed>  $row
     */
    private function fill(User $actor, Workspace $workspace, ProductImportApplyContext $context, int $productId, array $row, string $file): ProductImportApplyRowOutcome
    {
        $sourceRow = (int) $row['source_row'];
        $notes = [];
        foreach ($this->heldOf($context, $row) as $code => $reason) {
            $notes[] = __('product_import.apply.held.'.$reason, ['field' => $context->labelOf($code)]);
        }
        $clear = [];
        foreach ($this->dynamicPayload($context, $row['fields']) as $item) {
            $rows = $context->conflict($productId, $item['code']);
            if ($rows !== null) {
                $notes[] = __('product_import.apply.held.rows', ['field' => $context->labelOf($item['code']), 'rows' => implode(', ', $rows)]);
            } elseif (! $context->isFieldAsPlanned($item['code'])) {
                $notes[] = __('product_import.apply.held.changed', ['field' => $context->labelOf($item['code'])]);
            } else {
                $clear[] = $item;
            }
        }

        try {
            $done = DB::transaction(fn (): ?array => $context->isStill($productId)
                ? $this->characteristics->fillFromFile($actor, $workspace, $productId, $this->given($clear), $file.', '.$sourceRow, $context->fieldStamps())
                : null, 3);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('product_import.fill_row_failed', ['workspace_id' => (string) $workspace->id, 'source_row' => $sourceRow, 'product_id' => $productId, 'exception' => $exception]);
            $done = null;
        }
        if ($done === null) {
            return new ProductImportApplyRowOutcome($sourceRow, $this->stringField($row['fields'], 'sku'), ProductImportApplyRowOutcome::RESULT_SKIPPED, __('product_import.apply.reason.changed'), productId: $productId);
        }
        foreach (['filled', 'asked', 'different', 'foreign', 'unknown', 'changed'] as $kind) {
            if ($done[$kind] !== []) {
                $notes[] = __('product_import.apply.fill.'.$kind, ['fields' => implode(', ', $done[$kind])]);
            }
        }

        return new ProductImportApplyRowOutcome(
            sourceRow: $sourceRow,
            sku: $this->stringField($row['fields'], 'sku'),
            result: match (true) {
                $done['filled'] !== [] => ProductImportApplyRowOutcome::RESULT_FILLED,
                $done['asked'] !== [] => ProductImportApplyRowOutcome::RESULT_ASKED,
                default => ProductImportApplyRowOutcome::RESULT_SKIPPED,
            },
            reason: $notes === [] ? __('product_import.apply.fill.nothing') : implode(' | ', $notes),
            productId: $productId,
            filled: count($done['filled']),
            asked: count($done['asked']),
        );
    }

    /**
     * @param  array<int, array{code: string, value: mixed}>  $items
     * @return array<string, string>
     */
    private function given(array $items): array
    {
        return array_map(static fn (mixed $value): string => is_bool($value) ? ($value ? '1' : '0') : (string) $value, array_column($items, 'value', 'code'));
    }

    /**
     * @param  array{source_row: int, error_count: int, fields: array<string, mixed>}  $row
     * @param  array<string, int>  $seenSkus
     * @return array{kind: string, product?: int, reason?: string, sku?: string, first_row?: int, brand_unresolved?: bool, category_unresolved?: bool}
     */
    private function classifyRow(ProductImportApplyContext $context, array $row, array $seenSkus): array
    {
        $sku = trim((string) ($row['fields']['sku'] ?? ''));
        $match = $context->match($sku, $this->stringField($row['fields'], 'gtin'));
        if ($match['reason'] !== null) {
            return ['kind' => 'skip_uncertain', 'reason' => $match['reason']];
        }
        // What is wrong in one cell concerns only that characteristic of a product that is there. A new product needs the whole row.
        if ($match['product'] !== null) {
            return ['kind' => $this->dynamicPayload($context, $row['fields']) === [] && $this->heldOf($context, $row) === [] ? 'skip_sku_exists' : 'fill', 'product' => $match['product']];
        }

        if (($row['error_count'] ?? 0) > 0 || ($row['held'] ?? []) !== [] || ! array_key_exists('name', $row['fields'])) {
            return ['kind' => 'skip_errors'];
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
