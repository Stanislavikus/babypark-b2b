<?php

namespace App\Services\Localization;

use App\Enums\LocalizedProductField;
use App\Enums\TranslationState;
use App\Models\Product;
use App\Models\ProductLocalizedValueProvenance;
use App\Support\Localization\TextFingerprint;

/**
 * Derived state of one locale of one localized field. Pure logic: nothing is written and the
 * state is never stored (docs/03-DOMAIN_MODEL.md → "Multilingual product content" §4):
 *
 *  - missing  : the locale has no non-empty text;
 *  - outdated : the value was translated from a source locale (`source_locale` set) and the hash of
 *               the source text as it is now differs from the stored `source_hash`;
 *  - current  : everything else.
 */
final class TranslationStateResolver
{
    /**
     * @param  array<string, mixed>  $translations  the `<field>_translations` object
     * @param  array{source_locale?: ?string, source_hash?: ?string}|null  $provenance  provenance row of this locale, if any
     */
    public function resolve(array $translations, string $locale, ?array $provenance): TranslationState
    {
        $text = $translations[$locale] ?? null;
        if (! is_string($text) || trim($text) === '') {
            return TranslationState::Missing;
        }

        $sourceLocale = $provenance['source_locale'] ?? null;
        $storedHash = $provenance['source_hash'] ?? null;

        if (! is_string($sourceLocale) || $sourceLocale === '' || ! is_string($storedHash) || $storedHash === '') {
            return TranslationState::Current;
        }

        $sourceText = $translations[$sourceLocale] ?? null;
        $currentHash = TextFingerprint::hash(is_string($sourceText) ? $sourceText : '');

        return hash_equals($storedHash, $currentHash) ? TranslationState::Current : TranslationState::Outdated;
    }

    /** Read-only convenience: loads the provenance row of one locale of one field. */
    public function forProduct(Product $product, LocalizedProductField $field, string $locale): TranslationState
    {
        $row = ProductLocalizedValueProvenance::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('product_id', $product->getKey())
            ->where('field', $field->value)
            ->where('locale', $locale)
            ->first(['source_locale', 'source_hash']);

        return $this->resolve(
            (array) $product->getAttribute($field->translationsColumn()),
            $locale,
            $row === null ? null : ['source_locale' => $row->source_locale, 'source_hash' => $row->source_hash],
        );
    }
}
