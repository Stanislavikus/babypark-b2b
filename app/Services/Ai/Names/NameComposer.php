<?php

namespace App\Services\Ai\Names;

use App\Enums\AiNameBlock;
use App\Enums\AiNameProblem;
use Illuminate\Support\Str;

/** Composes a product name in every language by the rule of its type. No AI: what is unknown is reported, not invented. */
final class NameComposer
{
    private readonly NameParser $parser;

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<string>  $brands  brands the shop already has
     */
    public function __construct(private readonly array $settings, array $brands = [])
    {
        $this->parser = new NameParser($settings, $brands);
    }

    public function compose(NameProduct $product): NameResult
    {
        $facts = $this->parser->parse($product);
        $problems = [];
        $report = static function (AiNameProblem $problem, string $detail = '') use (&$problems): void {
            $problems[] = ['problem' => $problem, 'detail' => $detail];
        };

        $brand = filled($product->brand) ? $product->brand : $facts->brand;
        $model = filled($product->model) ? $product->model : $facts->model;
        // The field counts first. Several colours belong to variants, not to the name of the whole product.
        $label = count($product->colors) === 1 ? $product->colors[0] : null;
        $fieldColor = $label === null ? null : $this->parser->color($label);
        $color = $fieldColor ?? ($label === null && count($product->colors) === 0 ? $facts->color : null);
        $conflict = $fieldColor !== null && $facts->color !== null && $fieldColor['id'] !== $facts->color['id'];

        $orders = NameSettings::ordersFor($this->settings, $facts->type['id'] ?? null);
        $used = array_unique(array_merge(...array_values($orders)));
        $has = [
            'type' => $facts->type !== null,
            'brand' => $brand !== null,
            'model' => $model !== null,
            'color' => $color !== null || $label !== null,
            'tail' => $facts->tail !== [],
            'sku' => filled($product->sku),
        ];
        foreach ($this->settings['required'] as $block) {
            if (! $has[$block]) {
                $report(AiNameProblem::missing(AiNameBlock::from($block)), $block === 'type' ? $facts->firstWord : '');
            }
        }
        if (in_array('color', $used, true)) {
            if ($conflict) {
                $report(AiNameProblem::ColorConflict, self::form($facts->color, NameSettings::languages()[0], $facts->type).' / '.$label);
            } elseif ($label !== null && $color === null) {
                $report(AiNameProblem::ColorUntranslated, $label);
            }
        }
        $blocked = $problems !== [];

        $names = [];
        $untranslated = ['type' => [], 'color' => []];
        foreach ($orders as $locale => $order) {
            $texts = [
                'type' => $facts->type === null ? '' : self::form($facts->type, $locale),
                'brand' => (string) $brand,
                'model' => (string) $model,
                'color' => $color === null ? '' : self::form($color, $locale, $facts->type),
                'tail' => implode(', ', array_map(static fn (array $part): string => $part[$locale] ?? $part['en'], $facts->tail)),
                'sku' => (string) $product->sku,
            ];
            $complete = true;
            foreach (['type' => $facts->type, 'color' => $color] as $block => $row) {
                if ($row !== null && $texts[$block] === '' && in_array($block, $order, true)) {
                    $untranslated[$block][] = $locale;
                    $complete = false;
                }
            }
            $names[$locale] = $blocked || ! $complete ? null : self::join($order, $texts);
        }

        foreach ($untranslated as $block => $locales) {
            if ($locales !== []) {
                $report(
                    $block === 'type' ? AiNameProblem::TypeUntranslated : AiNameProblem::ColorUntranslated,
                    implode(', ', array_map(static fn (string $locale): string => __('ai.language.'.$locale), $locales)),
                );
            }
        }
        $longest = max(array_map(static fn (?string $name): int => mb_strlen((string) $name), $names));
        if ($longest > $this->settings['max_length']) {
            $report(AiNameProblem::TooLong, (string) $longest);
        }
        if ($facts->brand !== null) {
            $report(AiNameProblem::BrandFromName, $facts->brand);
        }
        if (blank($product->model) && $facts->model !== null) {
            $report(AiNameProblem::ModelFromName, $facts->model);
        }
        $extra = filled($product->model) && $facts->model !== null ? [$facts->model, ...$facts->extra] : $facts->extra;
        if ($extra !== []) {
            $report(AiNameProblem::ExtraWords, implode(' ', $extra));
        }

        return new NameResult($product, $facts, $names, $problems);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $agreesWith  type of the product
     */
    private static function form(array $row, string $locale, ?array $agreesWith = null): string
    {
        $forms = array_map(trim(...), explode('/', $row['words'][$locale]));

        return $forms[(int) array_search($agreesWith['gender'][$locale] ?? 'm', NameSettings::FORMS, true)] ?? $forms[0];
    }

    /**
     * @param  list<string>  $order
     * @param  array<string, string>  $texts
     */
    private static function join(array $order, array $texts): ?string
    {
        $name = '';
        foreach ($order as $block) {
            if ($texts[$block] === '') {
                continue;
            }
            // A brand or a model keeps its own spelling even at the start.
            $name = $name === ''
                ? (in_array($block, ['type', 'color'], true) ? Str::ucfirst($texts[$block]) : $texts[$block])
                : $name.(AiNameBlock::from($block)->isDetail() ? ', ' : ' ').$texts[$block];
        }

        return $name === '' ? null : $name;
    }
}
