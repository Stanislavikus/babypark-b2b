<?php

namespace App\Services\Catalog\VariantGroups;

use App\Enums\AiNameBlock;
use App\Enums\AiNameWordKind;
use App\Services\Ai\Names\NameComposer;
use App\Services\Ai\Names\NameProduct;
use App\Services\Ai\Names\NameResult;
use App\Services\Ai\Names\NameSettings;
use Illuminate\Support\Str;

/** Names of a proposed common product and of its variants, composed by the rule of names. Nothing is stored. */
final class GroupNames
{
    private readonly NameComposer $composer;

    /**
     * @param  array<string, mixed>  $settings  rule and dictionary of names
     * @param  list<string>  $brands
     * @param  list<NameProduct>  $neighbours  other products of the shop
     */
    public function __construct(private readonly array $settings, private readonly array $brands, array $neighbours = [])
    {
        $this->composer = new NameComposer($settings, $brands, $neighbours);
    }

    /** @return array{common: NameResult, variants: array<int, NameResult>} variants by their id */
    public function of(GroupProposal $proposal): array
    {
        $variants = [];
        foreach ($proposal->items as $item) {
            $byKey = array_column(array_map(static fn (NameProduct $variant): array => [$variant->key, $variant], $item->product->variants), 1, 0);
            foreach ($item->units as $unit) {
                $variants[$unit->id] = $this->composer->compose($byKey[(string) $unit->id] ?? $item->product);
            }
        }

        return ['common' => $this->common($proposal), 'variants' => $variants];
    }

    /** What the buyer chooses by is never in the common name, even while only one value is left. */
    private function common(GroupProposal $proposal): NameResult
    {
        $settings = $this->settings;
        $leave = [];
        foreach ($proposal->axes as $code) {
            $field = GroupSettings::fieldCode($code);
            $leave[] = match ($code) {
                'color' => AiNameBlock::Color->value,
                'size' => AiNameBlock::Tail->value,
                default => AiNameBlock::FIELD.$field,
            };
            // A word that belongs to a choice is taken out of the name together with it.
            foreach ($settings['values'] as $index => $word) {
                if ($word['field'] === ($field ?? $code)) {
                    $settings['values'][$index]['kind'] = AiNameWordKind::Service->value;
                }
            }
        }
        $tails = array_map(static fn (GroupItem $item): string => json_encode($item->facts->tail), $proposal->items);
        if (count(array_unique($tails)) > 1) {
            $leave[] = AiNameBlock::Tail->value;
        }
        $without = static fn (array $orders): array => array_map(static fn (array $order): array => array_values(array_diff($order, $leave)), $orders);
        $settings['blocks'] = $without($settings['blocks']);
        $settings['type_blocks'] = array_map($without, $settings['type_blocks']);

        $product = $proposal->items[0]->product;
        $common = ['colors' => [], 'axes' => [], 'differing' => [], 'variants' => []];
        if ($proposal->beginning !== null) {
            // The rest of a name belongs to one of the variants. A brand known from the name only is kept in it.
            $facts = $proposal->items[0]->facts;
            $common += ['model' => null, 'source' => Str::squish(implode(' ', [$facts->type['found'] ?? '', blank($product->brand) ? $facts->brand : '', $proposal->beginning]))];
        } elseif (blank($product->model)) {
            // The names are already told apart into a model and a colour.
            $common += ['model' => $proposal->items[0]->facts->model];
        }

        return (new NameComposer($settings, $this->brands))->compose(new NameProduct(...[...get_object_vars($product), ...$common]));
    }

    /** @return list<string> fields the rules of names use */
    public static function fields(array $settings): array
    {
        return array_values(array_filter(array_map(AiNameBlock::fieldCode(...), NameSettings::usedBlocks($settings))));
    }
}
