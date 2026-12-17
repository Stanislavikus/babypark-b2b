<?php

namespace App\Filament\Support;

use App\Rules\ValidGs1Gtin;
use App\Support\Fields\FieldLimits;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\View;
use Illuminate\Contracts\Support\Htmlable;

final class FieldCharacterCounter
{
    public static function applyTextInput(
        TextInput $field,
        string $limitCode,
        string|Htmlable|Closure|null $helperText = null,
        bool $skuMagentoHint = false,
        ?int $hardOverride = null,
    ): TextInput {
        $soft = FieldLimits::soft($limitCode);
        $hard = $hardOverride ?? FieldLimits::hard($limitCode);

        if ($hard !== null) {
            $field->maxLength($hard);
        }

        if ($limitCode === FieldLimits::CODE_BARCODE_EAN) {
            $field
                ->regex('/^\d*$/')
                ->rule(new ValidGs1Gtin);
        }

        self::attachBelowCounter($field, $helperText, [
            'mode' => $hard === null ? 'unlimited' : 'limited',
            'soft' => $soft,
            'hard' => $hard,
            'skuMagentoWarning' => $skuMagentoHint || $limitCode === FieldLimits::CODE_SKU,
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
        ]);

        return $field;
    }

    /**
     * @param  array{mode: string, soft: ?int, hard: ?int, skuMagentoWarning: bool}  $config
     */
    private static function attachBelowCounter(
        Field $field,
        string|Htmlable|Closure|null $helperText,
        array $config,
    ): void {
        $field->belowContent(function (Component $component) use ($config, $helperText) {
            $resolvedHelper = self::helperTextString($component->evaluate($helperText));

            return View::make('filament.support.field-character-counter', [
                'mode' => $config['mode'],
                'soft' => $config['soft'],
                'hard' => $config['hard'],
                'helperText' => $resolvedHelper,
                'skuMagentoWarning' => $config['skuMagentoWarning'],
            ]);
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
