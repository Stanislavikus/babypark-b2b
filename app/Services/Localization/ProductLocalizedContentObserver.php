<?php

namespace App\Services\Localization;

use App\Enums\LocalizedProductField;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * Keeps the translation objects in step with legacy writes of the scalar columns
 * (docs/03-DOMAIN_MODEL.md → "Multilingual product content" §3: "A legacy write that sets only a
 * projection column is treated as a primary-locale write and re-synced into the translation object").
 *
 * Covers everything that goes through Eloquent events: Filament forms, imports, Odoo intake,
 * Magento receive, `$product->name = '…'; $product->save()`. Writes through the query builder
 * (`DB::table('products')->update(…)`, `Product::query()->update(…)`) do not fire model events
 * and are NOT covered; re-running `content:backfill-product-translations` repairs rows that were
 * created that way (it fills empty translation objects only).
 *
 *  - INSERT: the translation objects are part of the same INSERT (primary locale = the text of the
 *    scalar column); the provenance rows follow right after.
 *  - UPDATE of a scalar column: the writer re-reads the row under a lock and merges the primary
 *    locale into it (applyLegacyPrimaryWrite), so a stale in-memory copy never wipes other locales.
 *
 * The origin recorded is `manual` unless the caller wraps the save in
 * LocalizedWriteContext::withOrigin(…). Saves made by ProductLocalizedValueWriter itself are
 * ignored (LocalizedWriteContext::suppress()).
 */
final class ProductLocalizedContentObserver
{
    /**
     * Eloquent resolves a fresh observer instance for every event, so what `creating` decided has to
     * live outside the instance until `created` runs (keyed by the model, released with it).
     *
     * @var ?WeakMap<Product, array{primary: string, fields: list<LocalizedProductField>}>
     */
    private static ?WeakMap $pendingCreates = null;

    public function __construct(
        private readonly ProductLocalizedValueWriter $writer,
        private readonly ContentLocaleResolver $locales,
        private readonly LocalizedProvenanceRecorder $provenance,
    ) {}

    public function creating(Product $product): void
    {
        if (LocalizedWriteContext::isSuppressed()) {
            return;
        }

        $primary = null;
        $fields = [];

        foreach (LocalizedProductField::cases() as $field) {
            $existing = $product->getAttribute($field->translationsColumn());
            $map = is_array($existing) ? $existing : [];
            $text = $this->text($product->getAttribute($field->projectionColumn()));

            if ($text !== null && trim($text) !== '' && $product->workspace_id !== null) {
                $primary ??= $this->locales->primary((string) $product->workspace_id);
                $map[$primary] = $text;
                $fields[] = $field;
            }

            // A new row never starts with NULL translation columns: always an (empty) object.
            $product->setAttribute($field->translationsColumn(), $map);
        }

        if ($fields !== []) {
            self::pendingCreates()[$product] = ['primary' => (string) $primary, 'fields' => $fields];
        }
    }

    public function created(Product $product): void
    {
        $pending = self::pendingCreates()[$product] ?? null;
        unset(self::pendingCreates()[$product]);

        if ($pending === null || LocalizedWriteContext::isSuppressed()) {
            return;
        }

        $origin = LocalizedWriteContext::currentOrigin();
        $actorId = $this->actorId();

        DB::transaction(function () use ($product, $pending, $origin, $actorId): void {
            foreach ($pending['fields'] as $field) {
                $this->provenance->record(
                    workspaceId: (string) $product->workspace_id,
                    productId: (int) $product->getKey(),
                    field: $field,
                    locale: $pending['primary'],
                    origin: $origin,
                    sourceLocale: null,
                    sourceHash: null,
                    actorId: $actorId,
                    aiSuggestionId: null,
                    valueChanged: true,
                );
            }
        });
    }

    public function updated(Product $product): void
    {
        if (LocalizedWriteContext::isSuppressed()) {
            return;
        }

        $values = [];
        foreach (LocalizedProductField::cases() as $field) {
            if ($product->wasChanged($field->projectionColumn())) {
                $values[$field->value] = $this->text($product->getAttribute($field->projectionColumn()));
            }
        }

        if ($values === []) {
            return;
        }

        $this->writer->applyLegacyPrimaryWrite($product, $values, LocalizedWriteContext::currentOrigin(), $this->actorId());
    }

    /** @return WeakMap<Product, array{primary: string, fields: list<LocalizedProductField>}> */
    private static function pendingCreates(): WeakMap
    {
        return self::$pendingCreates ??= new WeakMap;
    }

    /** Only staff users have a row in `users`; a B2B customer session must not be written there. */
    private function actorId(): ?int
    {
        $user = Auth::user();

        return $user instanceof User ? (int) $user->getKey() : null;
    }

    private function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
