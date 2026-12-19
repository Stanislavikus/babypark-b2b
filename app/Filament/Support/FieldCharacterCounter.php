<?php

namespace App\Filament\Support;

use App\Support\Fields\FieldLimits;
use App\Support\Fields\ProductFieldValidation;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

final class FieldCharacterCounter
{
    public static function applyTextInput(
        TextInput $field,
        string $limitCode,
        string|Htmlable|Closure|null $helperText = null,
        bool $skuMagentoHint = false,
        ?int $hardOverride = null,
        string|Closure|null $eanStoredValueForChecksumWarning = null,
    ): TextInput {
        $soft = FieldLimits::soft($limitCode);
        $hard = $hardOverride ?? FieldLimits::hard($limitCode);

        if ($hard !== null) {
            $field->maxLength($hard);
        }

        if ($limitCode === FieldLimits::CODE_BARCODE_EAN) {
            $field->regex('/^\d*$/');
        }

        self::attachBelowCounter($field, $helperText, [
            'mode' => $hard === null ? 'unlimited' : 'limited',
            'soft' => $soft,
            'hard' => $hard,
            'skuMagentoWarning' => $skuMagentoHint || $limitCode === FieldLimits::CODE_SKU,
            'eanStoredValueForChecksumWarning' => $eanStoredValueForChecksumWarning,
        ]);

        return $field;
    }

    public static function applyTextarea(
        Textarea $field,
        string $limitCode,
        string|Htmlable|Closure|null $helperText = null,
        ?int $hardOverride = null,
    ): Textarea {
        $soft = FieldLimits::soft($limitCode);
        $hard = $hardOverride ?? FieldLimits::hard($limitCode);

        if ($hard !== null) {
            $field->maxLength($hard);
        }

        self::attachBelowCounter($field, $helperText, [
            'mode' => 'limited',
            'soft' => $soft,
            'hard' => $hard,
            'skuMagentoWarning' => false,
            'eanStoredValueForChecksumWarning' => null,
        ]);

        return $field;
    }

    public static function applyRichEditor(RichEditor $field): RichEditor
    {
        self::attachBelowCounter($field, null, [
            'mode' => 'rich',
            'soft' => null,
            'hard' => null,
            'skuMagentoWarning' => false,
            'eanStoredValueForChecksumWarning' => null,
        ]);

        return $field;
    }

    /**
     * @param  array{
     *   mode: string,
     *   soft: ?int,
     *   hard: ?int,
     *   skuMagentoWarning: bool,
     *   eanStoredValueForChecksumWarning: string|Closure|null
     * }  $config
     */
    private static function attachBelowCounter(
        Field $field,
        string|Htmlable|Closure|null $helperText,
        array $config,
    ): void {
        $field->belowContent(function (Component $component) use ($config, $helperText) {
            $resolvedHelper = self::helperTextString($component->evaluate($helperText));
            $storedEan = $config['eanStoredValueForChecksumWarning'] !== null
                ? (string) ($component->evaluate($config['eanStoredValueForChecksumWarning']) ?? '')
                : '';
            $showChecksumWarning = ProductFieldValidation::storedBarcodeNeedsChecksumWarning(
                $storedEan !== '' ? $storedEan : null,
            );

            return new HtmlString(Blade::render('filament.support.field-character-counter', [
                'counterMode' => $config['mode'],
                'softLimit' => $config['soft'],
                'hardLimit' => $config['hard'],
                'helperText' => $resolvedHelper,
                'skuMagentoWarning' => $config['skuMagentoWarning'],
                'storedEan' => $storedEan,
                'checksumWarningMessage' => $showChecksumWarning
                    ? __('products.fields.barcode_ean_checksum_warning')
                    : null,
            ]));
        });
    }

    private static function helperTextString(string|Htmlable|null $helperText): ?string
    {
        if ($helperText === null) {
            return null;
        }

        if ($helperText instanceof Htmlable) {
            return strip_tags($helperText->toHtml());
        }

        return $helperText;
    }
}
