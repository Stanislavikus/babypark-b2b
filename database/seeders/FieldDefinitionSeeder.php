<?php

namespace Database\Seeders;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Services\Catalog\Brands\BrandFieldPath;
use Illuminate\Database\Seeder;
use RuntimeException;

class FieldDefinitionSeeder extends Seeder
{
    public function run(): void
    {
        $definitions = array_merge(
            $this->systemAttributes(),
            $this->platformLibraryAttributes(),
        );

        $this->seedDefinitions($definitions);
    }

    /**
     * @param  array<int, array<string, mixed>>  $definitions
     */
    protected function seedDefinitions(array $definitions): void
    {
        foreach ($definitions as $seed) {
            $definition = $this->upsertDefinition($seed);

            foreach ($this->objectTypesForValueLevel($seed['value_level']) as $objectType) {
                $this->upsertBinding($definition, $objectType, $seed);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $seed
     */
    private function upsertDefinition(array $seed): FieldDefinition
    {
        $workspaceId = $seed['workspace_id'] ?? null;
        $scope = $seed['scope'];
        $code = $seed['code'];

        $expected = [
            'workspace_id' => $workspaceId,
            'code' => $code,
            'data_type' => $seed['data_type'],
            'scope' => $scope,
            'localized_labels' => $seed['localized_labels'],
            'description' => null,
            'validation_rules' => $seed['validation_rules'],
            'is_localizable' => $seed['is_localizable'],
            'is_multi_value' => $seed['is_multi_value'],
            'status' => $seed['status'],
        ];

        $existing = FieldDefinition::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('scope', $scope)
            ->where('code', $code)
            ->first();

        if ($existing !== null) {
            $conflicts = $this->definitionConflicts($existing, $expected);

            if ($conflicts !== []) {
                throw new RuntimeException(
                    "Field definition conflict for code '{$code}':\n- ".implode("\n- ", $conflicts)
                );
            }

            return $existing;
        }

        return FieldDefinition::withoutWorkspaceScope()->create($expected);
    }

    /**
     * @param  array<string, mixed>  $seed
     */
    private function upsertBinding(FieldDefinition $definition, FieldObjectType $objectType, array $seed): FieldBinding
    {
        $workspaceId = $seed['workspace_id'] ?? null;

        $expected = [
            'workspace_id' => $workspaceId,
            'field_definition_id' => $definition->id,
            'object_type' => $objectType,
            'storage_type' => $seed['storage_type'],
            'storage_path' => $seed['storage_path'],
            'field_group' => $seed['attribute_group'],
            'is_required' => $seed['is_required'],
            'is_filterable' => $seed['is_filterable'],
            'is_sortable' => $seed['is_sortable'],
            'visibility_settings' => $seed['visibility_settings'],
            'sort_order' => $seed['sort_order'],
            'status' => $seed['status'],
        ];

        $existing = FieldBinding::withoutWorkspaceScope()
            ->where('field_definition_id', $definition->id)
            ->where('object_type', $objectType)
            ->first();

        if ($existing !== null) {
            $conflicts = $this->bindingConflicts($existing, $expected);

            if ($conflicts !== []) {
                throw new RuntimeException(
                    "Field binding conflict for '{$definition->code}' ({$objectType->value}):\n- ".implode("\n- ", $conflicts)
                );
            }

            return $existing;
        }

        return FieldBinding::withoutWorkspaceScope()->create($expected);
    }

    /**
     * @return list<FieldObjectType>
     */
    /**
     * @return list<FieldObjectType>
     */
    private function objectTypesForValueLevel(string $valueLevel): array
    {
        return match ($valueLevel) {
            'product' => [FieldObjectType::Product],
            'variant' => [FieldObjectType::ProductVariant],
            'both' => [FieldObjectType::Product, FieldObjectType::ProductVariant],
            default => throw new RuntimeException("Unknown value_level '{$valueLevel}'"),
        };
    }

    /**
     * @param  array<string, mixed>  $expected
     * @return list<string>
     */
    private function definitionConflicts(FieldDefinition $existing, array $expected): array
    {
        $conflicts = [];

        foreach (['data_type', 'scope', 'is_localizable', 'is_multi_value', 'status'] as $field) {
            $actual = $existing->{$field};
            $exp = $expected[$field];
            $expValue = $exp instanceof \BackedEnum ? $exp->value : $exp;
            $actualValue = $actual instanceof \BackedEnum ? $actual->value : $actual;

            if ((string) $actualValue !== (string) $expValue) {
                $conflicts[] = "{$field} expected ".json_encode($expValue).', got '.json_encode($actualValue);
            }
        }

        if (! $this->valuesSemanticallyEqual($existing->localized_labels, $expected['localized_labels'])) {
            $conflicts[] = 'localized_labels mismatch';
        }

        if (! $this->valuesSemanticallyEqual($existing->description, $expected['description'])) {
            $conflicts[] = 'description mismatch';
        }

        if (! $this->valuesSemanticallyEqual($existing->validation_rules, $expected['validation_rules'])) {
            $conflicts[] = 'validation_rules mismatch';
        }

        return $conflicts;
    }

    /**
     * @param  array<string, mixed>  $expected
     * @return list<string>
     */
    private function bindingConflicts(FieldBinding $existing, array $expected): array
    {
        $conflicts = [];

        foreach ([
            'workspace_id',
            'storage_type',
            'storage_path',
            'field_group',
            'status',
        ] as $field) {
            $actual = $existing->{$field};
            $exp = $expected[$field];
            $expValue = $exp instanceof \BackedEnum ? $exp->value : $exp;
            $actualValue = $actual instanceof \BackedEnum ? $actual->value : $actual;

            if ((string) $actualValue !== (string) $expValue) {
                $conflicts[] = "{$field} expected ".json_encode($expValue).', got '.json_encode($actualValue);
            }
        }

        // visibility_settings is intentionally excluded from conflict checks:
        // it is administrator-editable state (see FieldDefinitionResource
        // "Показувати в B2B" toggle), and existing bindings are never
        // overwritten by this seeder — no risk of silent data loss.

        // is_required, is_filterable, is_sortable, sort_order are intentionally
        // excluded from conflict checks: all four are administrator-editable
        // via FieldDefinitionResource's binding form and are genuinely persisted
        // (see EditFieldDefinition::handleRecordUpdate()) — existing bindings
        // are never overwritten by this seeder, so no risk of silent data loss.

        return $conflicts;
    }

    private function valuesSemanticallyEqual(mixed $a, mixed $b): bool
    {
        if (is_string($a) && $this->looksLikeJson($a)) {
            $a = json_decode($a, true);
        }

        if (is_string($b) && $this->looksLikeJson($b)) {
            $b = json_decode($b, true);
        }

        return $a == $b;
    }

    private function looksLikeJson(string $value): bool
    {
        return str_starts_with(trim($value), '{') || str_starts_with(trim($value), '[');
    }

    /**
     * Convention: for select-type dynamic attributes, variant_attribute_values.value_text
     * stores the stable option code (e.g. "blue", "m"), never the display label. Labels are
     * resolved from validation_rules.options[].labels at render time.
     *
     * @return array<int, array<string, mixed>>
     */
    private function systemAttributes(): array
    {
        $visibility = fn (bool $admin, bool $b2b): array => [
            'admin' => $admin,
            'b2b' => $b2b,
            'channels' => [],
        ];

        return [
            [
                'code' => 'internal_product_id',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Number,
                'storage_type' => AttributeStorageType::Column,
                'storage_path' => 'products.id',
                'attribute_group' => 'internal',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 10,
                'visibility_settings' => $visibility(true, false),
                'localized_labels' => ['uk' => 'Внутрішній ID товару'],
                'validation_rules' => null,
            ],
            [
                'code' => 'name',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Column,
                'storage_path' => 'products.name',
                'attribute_group' => 'basic_information',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 20,
                'visibility_settings' => $visibility(true, true),
                'localized_labels' => ['uk' => 'Назва'],
                'validation_rules' => null,
            ],
            [
                'code' => 'brand',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Relation,
                'storage_path' => 'products.brand_id',
                'attribute_group' => 'basic_information',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 30,
                'visibility_settings' => $visibility(true, true),
                'localized_labels' => ['uk' => 'Бренд'],
                'validation_rules' => null,
            ],
            [
                'code' => 'category',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Relation,
                'storage_path' => 'products.category_id',
                'attribute_group' => 'basic_information',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 40,
                'visibility_settings' => $visibility(true, true),
                'localized_labels' => ['uk' => 'Категорія'],
                'validation_rules' => null,
            ],
            [
                'code' => 'description',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'product',
                'data_type' => AttributeDataType::LongText,
                'storage_type' => AttributeStorageType::Column,
                'storage_path' => 'products.description',
                'attribute_group' => 'descriptions',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 50,
                'visibility_settings' => $visibility(true, true),
                'localized_labels' => ['uk' => 'Опис'],
                'validation_rules' => null,
            ],
            [
                'code' => 'status',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Boolean,
                'storage_type' => AttributeStorageType::Column,
                'storage_path' => 'products.is_active',
                'attribute_group' => 'basic_information',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 60,
                'visibility_settings' => $visibility(true, false),
                'localized_labels' => ['uk' => 'Статус'],
                'validation_rules' => null,
            ],
            [
                'code' => 'url',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Url,
                'storage_type' => AttributeStorageType::Column,
                'storage_path' => 'products.url',
                'attribute_group' => 'seo',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 70,
                'visibility_settings' => $visibility(true, false),
                'localized_labels' => ['uk' => 'URL товару'],
                'validation_rules' => null,
            ],
            [
                'code' => 'sku',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'variant',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Column,
                'storage_path' => 'product_variants.sku',
                'attribute_group' => 'identifiers',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 80,
                'visibility_settings' => $visibility(true, true),
                'localized_labels' => ['uk' => 'SKU'],
                'validation_rules' => null,
            ],
            [
                'code' => 'gtin',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'variant',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Column,
                'storage_path' => 'product_variants.barcode_ean',
                'attribute_group' => 'identifiers',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 90,
                'visibility_settings' => $visibility(true, true),
                'localized_labels' => ['uk' => 'GTIN'],
                'validation_rules' => null,
            ],
            [
                'code' => 'merchant_type',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Column,
                'storage_path' => 'products.merchant_type',
                'attribute_group' => 'basic_information',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 120,
                'visibility_settings' => $visibility(true, false),
                'localized_labels' => ['uk' => 'Внутрішній тип товару'],
                'validation_rules' => null,
            ],
            [
                'code' => 'net_weight',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Decimal,
                'storage_type' => AttributeStorageType::Column,
                'storage_path' => 'products.net_weight',
                'attribute_group' => 'logistics',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => false,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 130,
                'visibility_settings' => $visibility(true, false),
                'localized_labels' => ['uk' => 'Вага нетто'],
                'validation_rules' => null,
            ],
            [
                'code' => 'gross_weight',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Decimal,
                'storage_type' => AttributeStorageType::Column,
                'storage_path' => 'products.gross_weight',
                'attribute_group' => 'logistics',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => false,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 140,
                'visibility_settings' => $visibility(true, false),
                'localized_labels' => ['uk' => 'Вага брутто'],
                'validation_rules' => null,
            ],
            [
                'code' => 'volume_m3',
                'workspace_id' => null,
                'scope' => AttributeScope::System,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Decimal,
                'storage_type' => AttributeStorageType::Column,
                'storage_path' => 'products.volume_m3',
                'attribute_group' => 'logistics',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => false,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 150,
                'visibility_settings' => $visibility(true, false),
                'localized_labels' => ['uk' => "Об'єм, м³"],
                'validation_rules' => null,
            ],
            ...$this->canonicalProductColumnAttributes($visibility),
            ...$this->brandDataAttributes($visibility),
        ];
    }

    /**
     * @param  \Closure(bool, bool): array<string, mixed>  $visibility
     * @return array<int, array<string, mixed>>
     */
    protected function canonicalProductColumnAttributes(\Closure $visibility): array
    {
        $fields = [
            ['barcode_box', AttributeDataType::Text, 'products.barcode_box', 'identifiers', 200, false, ['en' => 'Box Barcode', 'uk' => 'Штрихкод коробки', 'ru' => 'Штрихкод коробки']],
            ['min_order_quantity', AttributeDataType::Number, 'products.min_order_quantity', 'b2b', 210, true, ['en' => 'Minimum Order Quantity', 'uk' => 'Мін. кількість замовлення', 'ru' => 'Мин. количество заказа']],
            ['order_step', AttributeDataType::Number, 'products.order_step', 'b2b', 220, true, ['en' => 'Order Step', 'uk' => 'Крок замовлення', 'ru' => 'Шаг заказа']],
            ['package_quantity', AttributeDataType::Number, 'products.package_quantity', 'logistics', 230, false, ['en' => 'Package Quantity', 'uk' => 'Кількість в упаковці', 'ru' => 'Количество в упаковке']],
            ['package_type', AttributeDataType::Text, 'products.package_type', 'logistics', 240, false, ['en' => 'Package Type', 'uk' => 'Тип упаковки', 'ru' => 'Тип упаковки']],
            ['units_per_box', AttributeDataType::Number, 'products.units_per_box', 'logistics', 250, false, ['en' => 'Units Per Box', 'uk' => 'Одиниць у коробці', 'ru' => 'Единиц в коробке']],
            ['boxes_per_pallet', AttributeDataType::Number, 'products.boxes_per_pallet', 'logistics', 260, false, ['en' => 'Boxes Per Pallet', 'uk' => 'Коробок на палеті', 'ru' => 'Коробок на паллете']],
            ['lead_time_days', AttributeDataType::Number, 'products.lead_time_days', 'logistics', 270, false, ['en' => 'Lead Time Days', 'uk' => 'Термін поставки (дні)', 'ru' => 'Срок поставки (дни)']],
            ['depth_mm', AttributeDataType::Number, 'products.depth_mm', 'logistics', 280, false, ['en' => 'Depth', 'uk' => 'Глибина', 'ru' => 'Глубина']],
            ['width_mm', AttributeDataType::Number, 'products.width_mm', 'logistics', 290, false, ['en' => 'Width', 'uk' => 'Ширина', 'ru' => 'Ширина']],
            ['height_mm', AttributeDataType::Number, 'products.height_mm', 'logistics', 300, false, ['en' => 'Height', 'uk' => 'Висота', 'ru' => 'Высота']],
            ['meta_title', AttributeDataType::Text, 'products.meta_title', 'seo', 310, false, ['en' => 'Meta Title', 'uk' => 'Meta заголовок', 'ru' => 'Meta заголовок']],
            ['meta_description', AttributeDataType::LongText, 'products.meta_description', 'seo', 320, false, ['en' => 'Meta Description', 'uk' => 'Meta опис', 'ru' => 'Meta описание']],
            ['buyer_summary', AttributeDataType::LongText, 'products.buyer_summary', 'descriptions', 330, false, ['en' => 'What Buyers Say', 'uk' => 'Що кажуть покупці', 'ru' => 'Что говорят покупатели']],
            ['faq', AttributeDataType::LongText, 'products.faq', 'descriptions', 340, false, ['en' => 'Questions And Answers', 'uk' => 'Питання та відповіді', 'ru' => 'Вопросы и ответы']],
        ];

        return array_map(fn (array $field): array => [
            'code' => $field[0],
            'workspace_id' => null,
            'scope' => AttributeScope::System,
            'value_level' => 'product',
            'data_type' => $field[1],
            'storage_type' => AttributeStorageType::Column,
            'storage_path' => $field[2],
            'attribute_group' => $field[3],
            'is_localizable' => false,
            'is_multi_value' => false,
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'status' => AttributeStatus::Active,
            'sort_order' => $field[4],
            'visibility_settings' => $visibility(true, $field[5]),
            'localized_labels' => $field[6],
            'validation_rules' => null,
        ], $fields);
    }

    /**
     * Data of the brand that a channel may receive with a product. It is edited in the brand, so the product card does not show it.
     *
     * @param  \Closure(bool, bool): array<string, mixed>  $visibility
     * @return array<int, array<string, mixed>>
     */
    protected function brandDataAttributes(\Closure $visibility): array
    {
        $fields = [
            ['brand_country', AttributeDataType::Text, BrandFieldPath::COUNTRY, 330, ['en' => 'Brand: Country', 'uk' => 'Бренд: країна', 'ru' => 'Бренд: страна']],
            ['brand_website', AttributeDataType::Url, BrandFieldPath::WEBSITE, 340, ['en' => 'Brand: Common Website', 'uk' => 'Бренд: спільний сайт', 'ru' => 'Бренд: общий сайт']],
            ['brand_product_website', AttributeDataType::Url, BrandFieldPath::PRODUCT_WEBSITE, 350, ['en' => 'Brand: Website for This Product', 'uk' => 'Бренд: сайт для цього товару', 'ru' => 'Бренд: сайт для этого товара']],
        ];

        return array_map(static fn (array $field): array => [
            'code' => $field[0],
            'workspace_id' => null,
            'scope' => AttributeScope::System,
            'value_level' => 'product',
            'data_type' => $field[1],
            'storage_type' => AttributeStorageType::Relation,
            'storage_path' => $field[2],
            'attribute_group' => 'basic_information',
            'is_localizable' => false,
            'is_multi_value' => false,
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'status' => AttributeStatus::Active,
            'sort_order' => $field[3],
            'visibility_settings' => $visibility(false, false),
            'localized_labels' => $field[4],
            'validation_rules' => null,
        ], $fields);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function platformLibraryAttributes(): array
    {
        return [
            [
                'code' => 'mpn',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'variant',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'identifiers',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => true,
                'status' => AttributeStatus::Active,
                'sort_order' => 95,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => [
                    'en' => 'Manufacturer Part Number',
                    'uk' => 'Артикул виробника',
                    'ru' => 'Артикул производителя',
                ],
                'validation_rules' => null,
            ],
            [
                'code' => 'color',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'variant',
                'data_type' => AttributeDataType::Select,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'characteristics',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 100,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['uk' => 'Колір'],
                'validation_rules' => [
                    'options' => [
                        ['code' => 'blue', 'labels' => ['uk' => 'Синій']],
                        ['code' => 'pink', 'labels' => ['uk' => 'Рожевий']],
                        ['code' => 'black', 'labels' => ['uk' => 'Чорний', 'ru' => 'Чёрный', 'en' => 'Black']],
                        ['code' => 'white', 'labels' => ['uk' => 'Білий', 'ru' => 'Белый', 'en' => 'White']],
                        ['code' => 'grey', 'labels' => ['uk' => 'Сірий', 'ru' => 'Серый', 'en' => 'Grey']],
                        ['code' => 'beige', 'labels' => ['uk' => 'Бежевий', 'ru' => 'Бежевый', 'en' => 'Beige']],
                        ['code' => 'brown', 'labels' => ['uk' => 'Коричневий', 'ru' => 'Коричневый', 'en' => 'Brown']],
                        ['code' => 'light_blue', 'labels' => ['uk' => 'Блакитний', 'ru' => 'Голубой', 'en' => 'Light blue']],
                        ['code' => 'green', 'labels' => ['uk' => 'Зелений', 'ru' => 'Зелёный', 'en' => 'Green']],
                        ['code' => 'mint', 'labels' => ['uk' => 'М’ятний', 'ru' => 'Мятный', 'en' => 'Mint']],
                        ['code' => 'red', 'labels' => ['uk' => 'Червоний', 'ru' => 'Красный', 'en' => 'Red']],
                        ['code' => 'purple', 'labels' => ['uk' => 'Фіолетовий', 'ru' => 'Фиолетовый', 'en' => 'Purple']],
                        ['code' => 'yellow', 'labels' => ['uk' => 'Жовтий', 'ru' => 'Жёлтый', 'en' => 'Yellow']],
                        ['code' => 'orange', 'labels' => ['uk' => 'Помаранчевий', 'ru' => 'Оранжевый', 'en' => 'Orange']],
                    ],
                ],
            ],
            [
                'code' => 'size',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'variant',
                'data_type' => AttributeDataType::Select,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'characteristics',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 110,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['uk' => 'Розмір'],
                'validation_rules' => [
                    'options' => [
                        ['code' => 'm', 'labels' => ['uk' => 'M']],
                    ],
                ],
            ],
            [
                'code' => 'condition',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'variant',
                'data_type' => AttributeDataType::Select,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'basic_information',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 120,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['en' => 'Condition', 'uk' => 'Стан', 'ru' => 'Состояние'],
                'validation_rules' => [
                    'options' => [
                        ['code' => 'new', 'labels' => ['en' => 'New', 'uk' => 'Новий', 'ru' => 'Новый']],
                        ['code' => 'used', 'labels' => ['en' => 'Used', 'uk' => 'Вживаний', 'ru' => 'Б/у']],
                        ['code' => 'refurbished', 'labels' => ['en' => 'Refurbished', 'uk' => 'Відновлений', 'ru' => 'Восстановленный']],
                    ],
                ],
            ],
            [
                'code' => 'short_description',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'descriptions',
                'is_localizable' => true,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 130,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['en' => 'Short Description', 'uk' => 'Короткий опис', 'ru' => 'Краткое описание'],
                'validation_rules' => null,
            ],
            [
                'code' => 'material',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'characteristics',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 140,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['en' => 'Material', 'uk' => 'Матеріал', 'ru' => 'Материал'],
                'validation_rules' => null,
            ],
            [
                'code' => 'country_of_origin',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'characteristics',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 150,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['en' => 'Country of Origin', 'uk' => 'Країна походження', 'ru' => 'Страна происхождения'],
                'validation_rules' => null,
            ],
            [
                'code' => 'manufacturer',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'basic_information',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 160,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['en' => 'Manufacturer', 'uk' => 'Виробник', 'ru' => 'Производитель'],
                'validation_rules' => null,
            ],
            [
                'code' => 'model',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'basic_information',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 170,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['en' => 'Model', 'uk' => 'Модель', 'ru' => 'Модель'],
                'validation_rules' => null,
            ],
            [
                'code' => 'compatibility',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'product',
                'data_type' => AttributeDataType::LongText,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'characteristics',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => false,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 180,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['en' => 'Compatibility', 'uk' => 'Сумісність', 'ru' => 'Совместимость'],
                'validation_rules' => null,
            ],
            [
                'code' => 'battery_type',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'product',
                'data_type' => AttributeDataType::Text,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'characteristics',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 190,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['en' => 'Battery Type', 'uk' => 'Тип батареї', 'ru' => 'Тип батареи'],
                'validation_rules' => null,
            ],
            [
                'code' => 'shipping_required',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'variant',
                'data_type' => AttributeDataType::Boolean,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'logistics',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 160,
                'visibility_settings' => ['admin' => true, 'b2b' => false, 'channels' => []],
                'localized_labels' => ['uk' => 'Потребує доставки'],
                'validation_rules' => null,
            ],
            [
                'code' => 'backorder_policy',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'variant',
                'data_type' => AttributeDataType::Select,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'availability',
                'is_localizable' => false,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => true,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 170,
                'visibility_settings' => ['admin' => true, 'b2b' => false, 'channels' => []],
                'localized_labels' => ['uk' => 'Замовлення за відсутності'],
                'validation_rules' => [
                    'options' => [
                        ['code' => 'deny', 'labels' => ['uk' => 'Не дозволяти']],
                        ['code' => 'continue', 'labels' => ['uk' => 'Дозволяти']],
                    ],
                ],
            ],
            [
                'code' => 'technical_characteristics',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'product',
                'data_type' => AttributeDataType::LongText,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'descriptions',
                'is_localizable' => true,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => false,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 180,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['uk' => 'Технічні характеристики'],
                'validation_rules' => null,
            ],
            [
                'code' => 'instructions',
                'workspace_id' => null,
                'scope' => AttributeScope::PlatformLibrary,
                'value_level' => 'product',
                'data_type' => AttributeDataType::LongText,
                'storage_type' => AttributeStorageType::Dynamic,
                'storage_path' => null,
                'attribute_group' => 'descriptions',
                'is_localizable' => true,
                'is_multi_value' => false,
                'is_required' => false,
                'is_filterable' => false,
                'is_sortable' => false,
                'status' => AttributeStatus::Active,
                'sort_order' => 190,
                'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
                'localized_labels' => ['uk' => 'Інструкція'],
                'validation_rules' => null,
            ],
            ...$this->canonicalPlatformLibraryAttributes(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function canonicalPlatformLibraryAttributes(): array
    {
        return [
            $this->canonicalDynamicAttribute(
                code: 'pattern',
                valueLevel: 'both',
                dataType: AttributeDataType::Text,
                group: 'characteristics',
                sortOrder: 200,
                labels: ['en' => 'Pattern', 'uk' => 'Візерунок', 'ru' => 'Узор'],
                isFilterable: true,
            ),
            $this->canonicalDynamicAttribute(
                code: 'style',
                valueLevel: 'both',
                dataType: AttributeDataType::Text,
                group: 'characteristics',
                sortOrder: 210,
                labels: ['en' => 'Style', 'uk' => 'Стиль', 'ru' => 'Стиль'],
                isFilterable: true,
            ),
            $this->canonicalDynamicAttribute(
                code: 'warranty',
                valueLevel: 'product',
                dataType: AttributeDataType::LongText,
                group: 'descriptions',
                sortOrder: 220,
                labels: ['en' => 'Warranty Description', 'uk' => 'Гарантія', 'ru' => 'Гарантия'],
                isLocalizable: true,
            ),
        ];
    }

    /**
     * @param  array<string, string>  $labels
     * @return array<string, mixed>
     */
    private function canonicalDynamicAttribute(
        string $code,
        string $valueLevel,
        AttributeDataType $dataType,
        string $group,
        int $sortOrder,
        array $labels,
        bool $isLocalizable = false,
        bool $isFilterable = false,
    ): array {
        return [
            'code' => $code,
            'workspace_id' => null,
            'scope' => AttributeScope::PlatformLibrary,
            'value_level' => $valueLevel,
            'data_type' => $dataType,
            'storage_type' => AttributeStorageType::Dynamic,
            'storage_path' => null,
            'attribute_group' => $group,
            'is_localizable' => $isLocalizable,
            'is_multi_value' => false,
            'is_required' => false,
            'is_filterable' => $isFilterable,
            'is_sortable' => false,
            'status' => AttributeStatus::Active,
            'sort_order' => $sortOrder,
            'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
            'localized_labels' => $labels,
            'validation_rules' => null,
        ];
    }
}
