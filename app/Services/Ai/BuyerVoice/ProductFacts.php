<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\AttributeDataType;
use App\Enums\FieldObjectType;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductActiveOptionalGroup;
use App\Models\ProductTypeFieldPlacement;
use App\Models\Workspace;
use App\Services\Ai\Names\NameCatalog;
use App\Services\Ai\Names\NameField;
use App\Services\Ai\Names\NameParser;
use App\Services\Ai\Names\NameProduct;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Localization\ContentLocaleResolver;

/** Characteristics of products as an answer uses them: the filled ones and those the type of the product still waits for. */
final class ProductFacts
{
    public function __construct(
        private readonly NameCatalog $catalog,
        private readonly ContentLocaleResolver $locales,
    ) {}

    /**
     * @param  list<int>  $productIds
     * @return array<int, array<string, array{label: string, labels: array<string, string>, value: string, texts: array<string, string>, is_yes: bool|null, is_yes_no: bool, lacks_unit: bool, unit: string, is_choice: bool, placement: string|null}>> by product and code
     */
    public function of(Workspace $workspace, array $productIds): array
    {
        $fields = $this->catalog->fields($workspace, withYesNo: true);
        $empty = $this->placements($workspace, $productIds, $fields);
        // The units a shop knows, with its own ones: «net» or «max» in brackets is none.
        $units = array_keys(NameParser::units(ProcessVersions::of(NameSettings::class)->settings($workspace)['units']));
        $facts = [];
        foreach ($this->catalog->products($workspace, max(1, count($productIds)), $productIds, array_keys($fields)) as $product) {
            $facts[(int) $product->key] = $this->ofProduct($workspace, $product, $fields, $empty[(int) $product->key] ?? [], $units);
        }

        return $facts;
    }

    /**
     * @param  array<string, FieldDefinition>  $fields
     * @param  list<string>  $units  patterns of their spellings
     * @param  array<string, string>  $placements  code => placement of a field this product may have
     * @return array<string, array<string, mixed>>
     */
    private function ofProduct(Workspace $workspace, NameProduct $product, array $fields, array $placements, array $units): array
    {
        $main = $this->locales->primary($workspace);
        $facts = [];
        foreach ($product->fields + array_fill_keys(array_keys($placements), null) as $code => $field) {
            $definition = $fields[$code];
            $label = $definition->localizedLabel($main);
            $isYesNo = $definition->data_type === AttributeDataType::Boolean;
            $facts[$code] = [
                'label' => $label,
                'labels' => array_filter((array) $definition->localized_labels, filled(...)),
                'value' => $field->text ?? '',
                'texts' => $field === null ? [] : self::texts($definition, $field, $main),
                'is_yes' => $isYesNo && $field !== null ? $field->text === __('buyer_voice.yes', locale: NameSettings::languages()[0]) : null,
                'is_yes_no' => $isYesNo,
                // Things are counted in whole numbers, so a fraction is always a measure.
                'lacks_unit' => $field !== null && is_numeric($field->text) && str_contains($field->text, '.') && ! self::namesUnit($label),
                'unit' => array_find($units, static fn (string $spellings): bool => preg_match('/(?:,\s*|\()(?:'.$spellings.')\.?\)?$/iu', $label) === 1) ?? '',
                'is_choice' => false,
                'placement' => $placements[$code] ?? null,
            ];
        }
        foreach ($product->axes + $product->differing + ['color' => $product->colors] as $code => $values) {
            if ($values !== []) {
                $facts[$code] = [
                    'label' => isset($fields[$code]) ? $fields[$code]->localizedLabel($main) : __('buyer_voice.field.'.$code),
                    'labels' => [],
                    'value' => implode(' / ', $values),
                    'texts' => [],
                    'is_yes' => null,
                    'is_yes_no' => false,
                    'lacks_unit' => false,
                    'unit' => '',
                    'is_choice' => true,
                    'placement' => null,
                ];
            }
        }
        ksort($facts);

        return $facts;
    }

    /** «Вага, кг», «Weight (kg)». */
    private static function namesUnit(string $label): bool
    {
        return preg_match('/(?:,\s*|\()[\p{L}%°][^\s,()]{0,5}\)?$/u', $label) === 1;
    }

    /** @return array<string, string> the value by language, only where the shop has it in that language */
    private static function texts(FieldDefinition $definition, NameField $field, string $main): array
    {
        // An option without a name in the main language has one only in another language.
        $isOption = in_array($definition->data_type, [AttributeDataType::Select, AttributeDataType::MultiSelect], true);

        return array_filter($field->texts + ($isOption ? [] : [$main => $field->text]), static fn (string $text): bool => $text !== '');
    }

    /**
     * Fields of the whole product by its type, without the groups that are switched off for it.
     *
     * @param  list<int>  $productIds
     * @param  array<string, FieldDefinition>  $fields
     * @return array<int, array<string, string>> product => code => placement
     */
    private function placements(Workspace $workspace, array $productIds, array $fields): array
    {
        $codes = array_column($fields, 'code', 'id');
        $types = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($productIds)->pluck('product_type_id', 'id');
        $placements = ProductTypeFieldPlacement::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->whereIn('product_type_id', $types->filter()->unique()->values())
            ->with(['fieldBinding' => static fn ($query) => $query->withoutGlobalScopes(), 'groupPlacement' => static fn ($query) => $query->withoutGlobalScopes()])
            ->orderBy('sort_order')->orderBy('id')->get()
            ->filter(static fn (ProductTypeFieldPlacement $placement): bool => $placement->fieldBinding instanceof FieldBinding
                && $placement->fieldBinding->object_type === FieldObjectType::Product && isset($codes[$placement->fieldBinding->field_definition_id]))
            ->groupBy('product_type_id');
        $switches = ProductActiveOptionalGroup::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('product_id', $productIds)->get()
            ->mapWithKeys(static fn (ProductActiveOptionalGroup $group): array => [$group->product_id.'|'.$group->product_type_group_placement_id => (bool) $group->is_active]);

        $foreign = $this->catalog->foreignCodes($workspace, $types->filter()->map(strval(...))->all());
        $result = [];
        foreach ($types as $productId => $type) {
            foreach ($placements->get($type, []) as $placement) {
                if (isset($foreign[$type][$codes[$placement->fieldBinding->field_definition_id]])) {
                    continue;
                }
                $group = $placement->groupPlacement;
                if ($group !== null && (! $group->is_optional || ($switches[$productId.'|'.$group->id] ?? (bool) $group->default_active))) {
                    $result[$productId][$codes[$placement->fieldBinding->field_definition_id]] ??= (string) $placement->id;
                }
            }
        }

        return $result;
    }
}
