<?php

namespace App\Services\Localization;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Models\Product;
use App\Services\Localization\Exceptions\LocalizedValueException;
use App\Support\Fields\FieldLimits;
use App\Support\Localization\TextFingerprint;
use Illuminate\Support\Facades\DB;

/**
 * The only way to write ONE locale of Product core text
 * (name, description, meta_title, meta_description).
 * See docs/03-DOMAIN_MODEL.md → "Multilingual product content" §2–§4.
 *
 * Contract (each point has a test in tests/Feature/Localization/ProductLocalizedValueWriterTest.php):
 *  1. `<field>_translations` only ever holds supported locale keys with non-empty strings; an empty
 *     string clears the key.
 *  2. The projection column (`products.name`, …) is recomputed in the SAME transaction: the primary
 *     locale value, else the first non-empty value in content_locales order. `name` is NOT NULL: an
 *     operation that would leave it without any value is rejected.
 *  3. Every operation runs under `lockForUpdate()` on the product row and re-reads the translation
 *     object from the database, so two locales of one field written in parallel never lose each other.
 *  4. The provenance row is created / updated (set) or deleted (clear) in the same transaction.
 *     `source_hash` = SHA-256 of the normalized source text (trim + collapsed whitespace).
 *  5. The provenance `workspace_id` is the workspace of the locked product row; a product instance
 *     or an explicit `$workspaceId` that disagrees with the database is rejected.
 *  6. Length limits are the existing F-1 limits (App\Support\Fields\FieldLimits). The text is stored
 *     exactly as given: the existing manual editing does not clean HTML on write either (Filament
 *     sanitizes rich text when it renders it), so no second set of rules is introduced here.
 *  7. A legacy write of the scalar column alone is brought into the translation object by
 *     applyLegacyPrimaryWrite(), called from ProductLocalizedContentObserver.
 */
final class ProductLocalizedValueWriter
{
    private const DEADLOCK_RETRY_ATTEMPTS = 5;

    public function __construct(
        private readonly ContentLocaleResolver $locales,
        private readonly LocalizedProvenanceRecorder $provenance,
    ) {}

    /**
     * Set one locale of one field. An empty (whitespace-only) text is a clear().
     *
     * @param  ?string  $workspaceId  optional guard: must equal the product's workspace
     *
     * @throws LocalizedValueException
     */
    public function set(
        Product $product,
        LocalizedProductField|string $field,
        string $locale,
        string $text,
        LocalizedValueOrigin $origin,
        ?string $sourceLocale = null,
        ?int $actorId = null,
        ?string $aiSuggestionId = null,
        ?string $workspaceId = null,
    ): LocalizedValueWriteResult {
        $field = $this->field($field);

        if (trim($text) === '') {
            return $this->clear($product, $field, $locale, $workspaceId);
        }

        if ($origin === LocalizedValueOrigin::AiAccepted && $actorId === null) {
            throw LocalizedValueException::actorRequired();
        }

        if (! $this->locales->isSupported($locale)) {
            throw LocalizedValueException::unsupportedLocale($locale);
        }

        if ($sourceLocale !== null) {
            if (! $this->locales->isSupported($sourceLocale)) {
                throw LocalizedValueException::unsupportedLocale($sourceLocale);
            }

            if ($sourceLocale === $locale) {
                throw LocalizedValueException::invalidSourceLocale($sourceLocale, $locale);
            }
        }

        $limit = FieldLimits::hard($field->limitCode());
        if ($limit !== null && mb_strlen($text) > $limit) {
            throw LocalizedValueException::valueTooLong($field->value, mb_strlen($text), $limit);
        }

        return $this->locked($product, $workspaceId, function (Product $locked, ContentLocaleSettings $settings) use (
            $product, $field, $locale, $text, $origin, $sourceLocale, $actorId, $aiSuggestionId,
        ): LocalizedValueWriteResult {
            $this->locales->assertEnabledIn($settings, $locale);

            $map = $this->currentMap($locked, $field);
            $before = $map[$locale] ?? null;

            $sourceHash = null;
            if ($sourceLocale !== null) {
                $sourceText = $map[$sourceLocale] ?? null;
                if (! is_string($sourceText) || trim($sourceText) === '') {
                    throw LocalizedValueException::sourceTextMissing($field->value, $sourceLocale);
                }

                $sourceHash = TextFingerprint::hash($sourceText);
            }

            $newMap = $this->normalizeMap([...$map, $locale => $text]);
            $projection = $this->projection($newMap, $settings);

            $projectionChanged = $this->stage($locked, $field, $newMap, $projection);
            $this->commit($locked);

            $provenanceChanged = $this->provenance->record(
                workspaceId: (string) $locked->workspace_id,
                productId: (int) $locked->getKey(),
                field: $field,
                locale: $locale,
                origin: $origin,
                sourceLocale: $sourceLocale,
                sourceHash: $sourceHash,
                actorId: $actorId,
                aiSuggestionId: $aiSuggestionId,
                valueChanged: $before !== $text,
            );

            $this->syncCaller($product, $locked, $field);

            $status = match (true) {
                $before === null => LocalizedValueWriteResult::Created,
                $before !== $text || $provenanceChanged => LocalizedValueWriteResult::Updated,
                default => LocalizedValueWriteResult::NoOp,
            };

            return new LocalizedValueWriteResult($status, $projectionChanged);
        });
    }

    /**
     * Remove one locale of one field and its provenance row.
     *
     * @throws LocalizedValueException
     */
    public function clear(
        Product $product,
        LocalizedProductField|string $field,
        string $locale,
        ?string $workspaceId = null,
    ): LocalizedValueWriteResult {
        $field = $this->field($field);

        if (! $this->locales->isSupported($locale)) {
            throw LocalizedValueException::unsupportedLocale($locale);
        }

        return $this->locked($product, $workspaceId, function (Product $locked, ContentLocaleSettings $settings) use (
            $product, $field, $locale,
        ): LocalizedValueWriteResult {
            $map = $this->currentMap($locked, $field);
            $hadValue = array_key_exists($locale, $map);

            unset($map[$locale]);
            $projection = $this->projection($map, $settings);

            if ($projection === null && $field->projectionIsRequired() && $hadValue) {
                throw LocalizedValueException::projectionWouldBeEmpty($field->value);
            }

            $projectionChanged = false;
            if ($hadValue) {
                $projectionChanged = $this->stage($locked, $field, $map, $projection);
                $this->commit($locked);
            }

            $provenanceRemoved = $this->provenance->remove(
                (string) $locked->workspace_id,
                (int) $locked->getKey(),
                $field,
                $locale,
            );

            $this->syncCaller($product, $locked, $field);

            return new LocalizedValueWriteResult(
                $hadValue || $provenanceRemoved ? LocalizedValueWriteResult::Deleted : LocalizedValueWriteResult::NoOp,
                $projectionChanged,
            );
        });
    }

    /**
     * Bring legacy writes of the scalar columns (`$product->name = '…'; $product->save()`) into the
     * translation object as writes of the workspace's PRIMARY locale (§3: "re-synced").
     * Called by ProductLocalizedContentObserver after the legacy save has been stored.
     *
     * The values are the ones the caller wrote (captured at event time), never re-read from the
     * column afterwards, so a concurrent projection recompute cannot be mistaken for a legacy write.
     *
     * @param  array<string, ?string>  $values  field name => value the caller wrote (null / '' = cleared)
     * @param  ?int  $actorId  confirming user for the provenance row, when there is one
     */
    public function applyLegacyPrimaryWrite(
        Product $product,
        array $values,
        LocalizedValueOrigin $origin,
        ?int $actorId = null,
    ): void {
        if ($values === [] || $product->workspace_id === null) {
            return;
        }

        $this->locked($product, null, function (Product $locked, ContentLocaleSettings $settings) use (
            $product, $values, $origin, $actorId,
        ): null {
            $primary = $settings->primary;
            $provenanceWork = [];

            foreach ($values as $fieldName => $written) {
                $field = LocalizedProductField::from($fieldName);
                $map = $this->currentMap($locked, $field);
                $before = $map[$primary] ?? null;
                $has = is_string($written) && trim($written) !== '';

                if ($has) {
                    $map[$primary] = $written;
                } else {
                    unset($map[$primary]);
                }

                $projection = $this->projection($map, $settings);

                // Cleared primary with nothing else to fall back on: keep exactly what the caller wrote.
                if ($projection === null) {
                    $projection = is_string($written) ? $written : ($field->projectionIsRequired() ? '' : null);
                }

                $this->stage($locked, $field, $map, $projection);

                if ($before !== ($has ? $written : null)) {
                    $provenanceWork[] = [$field, $has];
                }
            }

            $this->commit($locked);

            foreach ($provenanceWork as [$field, $has]) {
                if ($has) {
                    $this->provenance->record(
                        workspaceId: (string) $locked->workspace_id,
                        productId: (int) $locked->getKey(),
                        field: $field,
                        locale: $primary,
                        origin: $origin,
                        sourceLocale: null,
                        sourceHash: null,
                        actorId: $actorId,
                        aiSuggestionId: null,
                        valueChanged: true,
                    );
                } else {
                    $this->provenance->remove((string) $locked->workspace_id, (int) $locked->getKey(), $field, $primary);
                }
            }

            foreach ($values as $fieldName => $unused) {
                $this->syncCaller($product, $locked, LocalizedProductField::from($fieldName));
            }

            return null;
        });
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * @template T
     *
     * @param  callable(Product, ContentLocaleSettings): T  $operation
     * @return T
     */
    private function locked(Product $product, ?string $expectedWorkspaceId, callable $operation): mixed
    {
        if (! $product->exists || $product->getKey() === null) {
            throw LocalizedValueException::productNotFound((string) $product->getKey());
        }

        return DB::transaction(function () use ($product, $expectedWorkspaceId, $operation) {
            $locked = Product::withoutWorkspaceScope()
                ->whereKey($product->getKey())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof Product) {
                throw LocalizedValueException::productNotFound((string) $product->getKey());
            }

            $actualWorkspaceId = (string) $locked->workspace_id;

            foreach ([$product->getAttribute('workspace_id'), $expectedWorkspaceId] as $claimed) {
                if ($claimed !== null && (string) $claimed !== $actualWorkspaceId) {
                    throw LocalizedValueException::workspaceMismatch($product->getKey(), (string) $claimed, $actualWorkspaceId);
                }
            }

            return $operation($locked, $this->locales->settings($actualWorkspaceId));
        }, self::DEADLOCK_RETRY_ATTEMPTS);
    }

    private function field(LocalizedProductField|string $field): LocalizedProductField
    {
        return $field instanceof LocalizedProductField ? $field : LocalizedProductField::from($field);
    }

    /**
     * Current translation object of the locked row, reduced to the contract of invariant 1.
     *
     * @return array<string, string>
     */
    private function currentMap(Product $locked, LocalizedProductField $field): array
    {
        $stored = $locked->getAttribute($field->translationsColumn());

        return $this->normalizeMap(is_array($stored) ? $stored : []);
    }

    /**
     * Only supported locale keys, only non-empty strings, in config order (deterministic JSON).
     *
     * @param  array<mixed>  $map
     * @return array<string, string>
     */
    private function normalizeMap(array $map): array
    {
        $normalized = [];

        foreach ($this->locales->supported() as $locale) {
            $value = $map[$locale] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $normalized[$locale] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Primary locale value, else the first non-empty value in content_locales order; null when none.
     *
     * @param  array<string, string>  $map
     */
    private function projection(array $map, ContentLocaleSettings $settings): ?string
    {
        foreach ([$settings->primary, ...$settings->enabled] as $locale) {
            $value = $map[$locale] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Put the new translation object and projection of one field on the locked row (nothing is
     * written yet; see commit()).
     *
     * @param  array<string, string>  $map
     * @return bool whether the projection column changes
     */
    private function stage(Product $locked, LocalizedProductField $field, array $map, ?string $projection): bool
    {
        $translationsColumn = $field->translationsColumn();
        $projectionColumn = $field->projectionColumn();

        $stored = $locked->getAttribute($translationsColumn);
        $raw = $locked->getRawOriginal($translationsColumn);
        $mapChanged = ! is_array($stored)
            || ! $this->sameMap($stored, $map)
            || $raw === null
            || $raw === '';

        $current = $locked->getAttribute($projectionColumn);
        $projectionChanged = $projection !== null
            ? $current !== $projection
            // A cleared optional field with no value left in any locale empties its projection;
            // `name` never reaches this branch with null (rejected earlier).
            : (! $field->projectionIsRequired() && $current !== null);

        if ($mapChanged) {
            $locked->setAttribute($translationsColumn, $map);
        }

        if ($projectionChanged) {
            $locked->setAttribute($projectionColumn, $projection);
        }

        return $projectionChanged;
    }

    /**
     * One UPDATE for everything staged, under the model-events switch so the legacy observer does
     * not re-process the writer's own save.
     */
    private function commit(Product $locked): void
    {
        if ($locked->isDirty()) {
            LocalizedWriteContext::suppress(static fn () => $locked->save());
        }
    }

    /**
     * Key-order independent equality (MySQL returns JSON object keys in its own order).
     *
     * @param  array<mixed>  $stored
     * @param  array<string, string>  $map
     */
    private function sameMap(array $stored, array $map): bool
    {
        if (count($stored) !== count($map)) {
            return false;
        }

        foreach ($map as $locale => $text) {
            if (($stored[$locale] ?? null) !== $text) {
                return false;
            }
        }

        return true;
    }

    /** Copy the saved columns of this field onto the instance the caller is holding. */
    private function syncCaller(Product $caller, Product $locked, LocalizedProductField $field): void
    {
        if ($caller === $locked) {
            return;
        }

        $keys = [$field->translationsColumn(), $field->projectionColumn(), 'updated_at'];
        $attributes = $caller->getAttributes();
        $lockedAttributes = $locked->getAttributes();

        foreach ($keys as $key) {
            $attributes[$key] = $lockedAttributes[$key] ?? null;
        }

        $caller->setRawAttributes($attributes, false);
        $caller->syncOriginalAttributes($keys);
    }
}
