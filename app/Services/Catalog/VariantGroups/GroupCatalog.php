<?php

namespace App\Services\Catalog\VariantGroups;

use App\Enums\AttributeDataType;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Enums\MediaRole;
use App\Enums\ProductLifecycleStatus;
use App\Enums\VariantGroupTrust;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductMedia;
use App\Models\ProductType;
use App\Models\ProductVariant;
use App\Models\ProductVariantAxis;
use App\Models\SourceRecord;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use App\Services\Ai\Names\NameCatalog;
use App\Services\Ai\Names\NameFacts;
use App\Services\Ai\Names\NameParser;
use App\Services\Ai\Names\NameProduct;
use App\Services\Ai\Names\SiblingModels;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Media\MediaAssetSourceResolver;
use App\Services\Sync\FieldDefinitionOptionCatalog;
use Illuminate\Support\Collection;

/** Products of a workspace as the grouping sees them. Reads only. */
final class GroupCatalog
{
    private const COMPARED = [
        AttributeDataType::Text, AttributeDataType::LongText, AttributeDataType::Number, AttributeDataType::Decimal,
        AttributeDataType::Boolean, AttributeDataType::Select, AttributeDataType::MultiSelect,
    ];

    /** Read as characteristics of their own, or different for every product by nature. */
    private const OWN = ['internal_product_id', 'name', 'brand', 'model', 'category', 'sku', 'gtin', 'mpn', 'status'];

    /** The fields behind standard characteristics. */
    private const STANDARD = ['color', 'size'];

    /** @var array<string, Collection<int, FieldBinding>> by workspace */
    private array $bindings = [];

    public function __construct(
        private readonly NameCatalog $names,
        private readonly ContentLocaleResolver $locales,
        private readonly FieldDefinitionOptionCatalog $options,
        private readonly MediaAssetSourceResolver $images,
    ) {}

    /** @return array<string, GroupField> by code */
    public function fields(Workspace $workspace): array
    {
        $fields = [];
        foreach ($this->bindings($workspace)->groupBy(static fn (FieldBinding $binding): string => $binding->fieldDefinition->code) as $code => $bindings) {
            /** @var FieldDefinition $definition */
            $definition = $bindings->first()->fieldDefinition;
            $onVariant = $bindings->contains(static fn (FieldBinding $binding): bool => $binding->object_type === FieldObjectType::ProductVariant);
            $fields[$code] = new GroupField(
                $definition->localizedLabel(),
                $onVariant,
                $onVariant && $definition->data_type === AttributeDataType::Select && ! $definition->is_multi_value,
                $definition->data_type === AttributeDataType::LongText,
            );
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $settings  rules of the grouping
     * @param  array<string, mixed>  $nameSettings  dictionary by which supplier names are read
     * @param  list<string>  $nameFields  fields the rules of names use
     * @return list<GroupItem> newest first
     */
    public function items(Workspace $workspace, array $settings, array $nameSettings, array $nameFields, int $limit): array
    {
        $products = $this->names->products($workspace, $limit, codes: array_values(array_unique([...$nameFields, ...GroupSettings::fields($settings)])));
        $ids = array_map(static fn (NameProduct $product): int => (int) $product->key, $products);
        $cards = Product::query()->whereKey($ids)->where('lifecycle_status', '!=', ProductLifecycleStatus::Archived)->get()->keyBy('id');
        $variants = ProductVariant::query()->whereIn('product_id', $ids)->orderBy('id')->get(['id', 'product_id', 'sku', 'barcode_ean'])->groupBy('product_id');
        $primary = $this->locales->primary($workspace);
        [$fields, $variantFields] = $this->values($workspace, $cards, $variants->flatten(1)->pluck('id')->all(), $primary);
        $types = ProductType::query()->get(['id', 'localized_labels', 'is_default'])->keyBy('id');
        $images = $this->images($ids);
        $sourceGroups = $this->sourceGroups($cards);
        $axes = $this->axes($ids);
        $parser = new NameParser($nameSettings, $this->names->brands($workspace));
        $trust = VariantGroupTrust::from($settings['trust']);

        $parsed = [];
        foreach ($products as $product) {
            $parsed[$product->key] = $parser->parse((string) $product->original(), $product, self::knownWords($fields[(int) $product->key] ?? [], $settings));
        }
        $siblings = new SiblingModels(array_map(static fn (NameProduct $product): array => [$parsed[$product->key], $product], $products));

        $items = [];
        foreach ($products as $product) {
            $id = (int) $product->key;
            $card = $cards->get($id);
            $own = $variants->get($id, collect());
            if ($card === null || $own->isEmpty()) {
                continue;
            }
            $cardType = $types->get($card->product_type_id);
            // The basic type says only that nobody has chosen one.
            $cardType = $cardType?->is_default ? null : $cardType;
            $facts = $siblings->settle($parsed[$product->key], $product);
            // The model of the card stands in the name: the rest of the name is not another model.
            $isModelConfirmed = $facts->model !== null && self::contains((string) $product->original(), (string) $product->model);
            $typeId = $facts->type['id'] ?? ($cardType === null ? null : GroupSettings::CARD_TYPE.$cardType->id);
            $ruleFields = array_values(array_filter(array_map(
                static fn (array $row): ?string => in_array($row['role'], ['match', 'choose'], true) ? GroupSettings::fieldCode($row['code']) : null,
                GroupSettings::rolesFor($settings, $typeId),
            )));
            $cardTypeLabel = $cardType === null ? null : ($cardType->localized_labels[$primary] ?? reset($cardType->localized_labels) ?: $cardType->code);
            $shared = array_filter([
                'type' => $facts->type === null
                    ? GroupValue::of($cardTypeLabel, key: (string) $typeId)
                    : GroupValue::of($facts->type['words'][$primary] ?: $facts->type['found'], VariantGroupTrust::Name, $typeId),
                'brand' => GroupValue::choose(GroupValue::of($product->brand), GroupValue::of($facts->brand, VariantGroupTrust::Name), $trust),
                'model' => GroupValue::choose(GroupValue::of($product->model), $isModelConfirmed ? null : GroupValue::of($facts->model, VariantGroupTrust::Name), $trust),
                'words' => self::words($facts),
                ...self::prefixed($fields[$id] ?? []),
            ]);
            $isSimple = $own->count() === 1;
            $units = [];
            foreach ($own as $variant) {
                $read = $variantFields[$variant->id] ?? [];
                $values = [...$shared, ...self::prefixed(array_diff_key($read, array_flip(self::STANDARD))), 'color' => $read['color'] ?? null, 'size' => $read['size'] ?? null];
                // The name of a common product says nothing about one of its variants.
                $units[] = new GroupUnit($variant->id, $variant->sku, $variant->barcode_ean, array_filter(
                    $isSimple ? $this->withName($values, $facts, $parser, $primary, $ruleFields, $trust) : $values,
                ));
            }
            $items[] = new GroupItem(
                $id, $product, $facts, $typeId, $isSimple ? $units[0]->values : $shared, $units,
                $images[$id] ?? null, $cardType?->id, $cardTypeLabel, $sourceGroups[$id] ?? null,
                self::sourceCode($card, $fields[$id][$settings['group_field']] ?? null), $axes[$id] ?? [],
                $isModelConfirmed ? [$facts->model, ...$facts->extra] : $facts->extra,
            );
        }

        return $items;
    }

    /**
     * @param  array<string, GroupValue|null>  $values  of the card
     * @param  list<string>  $ruleFields
     * @return array<string, GroupValue|null> with what the supplier name says
     */
    private function withName(array $values, NameFacts $facts, NameParser $parser, string $locale, array $ruleFields, VariantGroupTrust $trust): array
    {
        $color = $facts->originalColor === null ? null : GroupValue::of($facts->originalColor, VariantGroupTrust::Name, self::colorKey($facts->color, $facts->originalColor));
        $card = $values['color'];
        $values['color'] = GroupValue::choose($card === null ? null : GroupValue::of($card->text, key: self::colorKey($parser->color($card->text), $card->text)), $color, $trust);

        // A measure that a field of the rule already holds is not a second characteristic.
        $known = array_filter(array_map(static fn (string $code): ?string => $values[GroupSettings::FIELD.$code]->text ?? null, $ruleFields));
        $size = array_filter(array_map(
            static fn (array $texts): string => (string) preg_replace('/^(?:розмір|размер|size|größe)\s+/iu', '', $texts[$locale] ?? reset($texts)),
            $facts->tail,
        ), static fn (string $text): bool => ! self::isCovered($text, $known));
        $values['size'] = GroupValue::choose($values['size'], GroupValue::of(implode(', ', $size), VariantGroupTrust::Name), $trust);

        foreach ($facts->values as $word) {
            if ($word['field'] === '') {
                continue;
            }
            $code = in_array($word['field'], self::STANDARD, true) ? $word['field'] : GroupSettings::FIELD.$word['field'];
            $text = $word['words'][$locale] ?? '';
            $name = GroupValue::of($text !== '' ? $text : $word['found'], VariantGroupTrust::Name);
            // Two words of one field are one value: «дуб, метал».
            $before = $values[$code] ?? null;
            $values[$code] = $before?->from === VariantGroupTrust::Name
                ? GroupValue::of($before->text.', '.$name->text, VariantGroupTrust::Name)
                : GroupValue::choose($before, $name, $trust);
        }

        return $values;
    }

    /** @param array<string, mixed>|null $row colour of the dictionary */
    private static function colorKey(?array $row, string $text): string
    {
        return $row === null ? GroupValue::key($text) : 'id:'.$row['id'];
    }

    /** @param list<string> $known */
    private static function isCovered(string $text, array $known): bool
    {
        if (in_array(GroupValue::key($text), array_map(GroupValue::key(...), $known), true)) {
            return true;
        }
        preg_match_all('/\d+(?:[.,]\d+)?/', $text, $numbers);
        preg_match_all('/\d+(?:[.,]\d+)?/', implode(' ', $known), $have);
        $plain = static fn (string $number): float => (float) str_replace(',', '.', $number);

        return $numbers[0] !== [] && array_diff(array_map($plain, $numbers[0]), array_map($plain, $have[0])) === [];
    }

    private static function contains(string $name, string $value): bool
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $value, flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return $parts !== [] && preg_match('/(?<![\p{L}\p{N}])'.implode('[^\p{L}\p{N}]*', $parts).'(?![\p{L}\p{N}])/iu', $name) === 1;
    }

    /**
     * Words of the dictionary that belong to no field: a collection, a version, a finish.
     */
    private static function words(NameFacts $facts): ?GroupValue
    {
        $words = array_filter($facts->values, static fn (array $word): bool => $word['field'] === '');
        $ids = array_column($words, 'id');
        sort($ids);

        return GroupValue::of(implode(', ', array_column($words, 'found')), VariantGroupTrust::Name, implode(' ', $ids));
    }

    /**
     * @param  array<string, GroupValue>  $values
     * @param  array<string, mixed>  $settings
     * @return list<string> values of fields a rule uses: the same word in the name says nothing new
     */
    private static function knownWords(array $values, array $settings): array
    {
        $texts = array_column(array_intersect_key($values, array_flip(GroupSettings::fields($settings))), 'text');

        return array_values(array_filter($texts, static fn (string $text): bool => preg_match('/\p{L}/u', $text) === 1));
    }

    /**
     * @param  array<string, GroupValue>  $values
     * @return array<string, GroupValue>
     */
    private static function prefixed(array $values): array
    {
        return array_combine(array_map(static fn (string $code): string => GroupSettings::FIELD.$code, array_keys($values)), $values);
    }

    /** @return Collection<int, FieldBinding> */
    private function bindings(Workspace $workspace): Collection
    {
        return $this->bindings[$workspace->id] ??= FieldBinding::query()
            ->where('status', AttributeStatus::Active)
            ->whereIn('object_type', [FieldObjectType::Product, FieldObjectType::ProductVariant])
            ->whereIn('storage_type', [AttributeStorageType::Column, AttributeStorageType::Dynamic])
            ->with('fieldDefinition')
            ->get()
            ->filter(static fn (FieldBinding $binding): bool => $binding->fieldDefinition !== null
                && $binding->fieldDefinition->status === AttributeStatus::Active
                && in_array($binding->fieldDefinition->workspace_id, [null, $workspace->id], true)
                && in_array($binding->fieldDefinition->data_type, self::COMPARED, true)
                && ! in_array($binding->fieldDefinition->code, self::OWN, true))
            ->sortBy(static fn (FieldBinding $binding): string => mb_strtolower($binding->fieldDefinition->localizedLabel()))
            ->values()->toBase();
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  list<int>  $variants
     * @return array{0: array<int, array<string, GroupValue>>, 1: array<int, array<string, GroupValue>>} by product, by variant
     */
    private function values(Workspace $workspace, Collection $products, array $variants, string $locale): array
    {
        $bindings = $this->bindings($workspace)->keyBy('id');
        $read = function (Collection $rows, string $owner) use ($bindings, $locale): array {
            $result = [];
            foreach ($rows as $row) {
                $definition = $bindings[$row->field_binding_id]->fieldDefinition;
                $value = $this->value($definition, $row->value_text ?? $row->value_num ?? $row->value_jsonb, $locale);
                if ($value !== null) {
                    $result[$row->{$owner}][$definition->code] = $value;
                }
            }

            return $result;
        };
        $common = $read(ProductFieldValue::query()->whereIn('field_binding_id', $bindings->keys())->whereIn('product_id', $products->keys())->get(), 'product_id');
        foreach ($bindings as $binding) {
            [$table, $column] = [...explode('.', (string) $binding->storage_path, 2), ''];
            if ($binding->storage_type !== AttributeStorageType::Column || $table !== 'products') {
                continue;
            }
            foreach ($products as $product) {
                $raw = $product->getAttribute($column);
                // A column of measures holds zero until somebody fills it.
                $value = is_numeric($raw) && (float) $raw === 0.0 ? null : $this->value($binding->fieldDefinition, $raw, $locale);
                if ($value !== null) {
                    $common[$product->id][$binding->fieldDefinition->code] = $value;
                }
            }
        }

        return [$common, $read(VariantFieldValue::query()->whereIn('field_binding_id', $bindings->keys())->whereIn('variant_id', $variants)->get(), 'variant_id')];
    }

    private function value(FieldDefinition $definition, mixed $raw, string $locale): ?GroupValue
    {
        if (in_array($definition->data_type, [AttributeDataType::Select, AttributeDataType::MultiSelect], true)) {
            $codes = array_values(array_filter((array) $raw, is_string(...)));
            sort($codes);

            return GroupValue::of(implode(', ', array_map(fn (string $code): string => $this->options->localizedOptionLabel($definition, $code, $locale), $codes)));
        }
        if (is_array($raw)) {
            $raw = $raw[$locale] ?? array_find($raw, is_string(...));
        }
        if ($definition->data_type === AttributeDataType::Boolean) {
            return $raw === null || $raw === '' ? null : GroupValue::of(__($raw && $raw !== 'false' ? 'ai.keywords.yes' : 'ai.keywords.no'));
        }
        if (in_array($definition->data_type, [AttributeDataType::Number, AttributeDataType::Decimal], true) && is_numeric($raw)) {
            $raw = str_contains((string) $raw, '.') ? rtrim(rtrim((string) $raw, '0'), '.') : (string) $raw;
        }
        if (! is_scalar($raw)) {
            return null;
        }

        return $definition->data_type === AttributeDataType::LongText
            ? GroupValue::of((string) $raw, key: hash('xxh128', trim((string) $raw)))
            : GroupValue::of((string) $raw);
    }

    /**
     * What the source itself says: its records are variants of one of its products. A parent with one variant says nothing
     * about others: in Odoo every separate card has its own.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, string>
     */
    private function sourceGroups(Collection $products): array
    {
        return SourceRecord::query()
            ->whereNotNull('parent_external_id')
            ->whereIn('product_variant_id', ProductVariant::query()->select('id')->whereIn('product_id', $products->keys()))
            ->with('productVariant:id,product_id')
            ->get(['id', 'workspace_id', 'data_source_id', 'parent_external_id', 'product_variant_id'])
            ->mapWithKeys(static fn (SourceRecord $record): array => [
                $record->productVariant->product_id => $record->data_source_id.'|'.$record->parent_external_id,
            ])->all();
    }

    private static function sourceCode(Product $product, ?GroupValue $code): ?GroupValue
    {
        return $code === null ? null : new GroupValue($code->text, $product->data_source_id.'|'.$code->key);
    }

    /**
     * @param  list<int>  $products
     * @return array<int, list<string>> declared choices by product
     */
    private function axes(array $products): array
    {
        return ProductVariantAxis::query()
            ->whereIn('product_id', $products)
            ->with('fieldBinding.fieldDefinition:id,code')
            ->orderBy('sort_order')
            ->get()
            ->groupBy('product_id')
            ->map(static fn (Collection $rows): array => $rows->map(static function (ProductVariantAxis $axis): string {
                $code = $axis->fieldBinding->fieldDefinition->code;

                return in_array($code, self::STANDARD, true) ? $code : GroupSettings::FIELD.$code;
            })->values()->all())
            ->all();
    }

    /**
     * @param  list<int>  $products
     * @return array<int, string>
     */
    private function images(array $products): array
    {
        return ProductMedia::query()
            ->whereIn('product_id', $products)
            ->where('role', MediaRole::Primary)
            ->with('asset')
            ->get()
            ->mapWithKeys(fn (ProductMedia $media): array => [$media->product_id => $this->images->sourceReference($media->asset)])
            ->filter()
            ->all();
    }
}
