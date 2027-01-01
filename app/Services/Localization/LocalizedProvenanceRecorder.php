<?php

namespace App\Services\Localization;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Models\ProductLocalizedValueProvenance;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Creates, updates and removes provenance rows (product_localized_value_provenance).
 * Always called inside the transaction of the operation that changes the value.
 * The table never holds text: only origin, source locale / hash and the confirming user.
 */
final class LocalizedProvenanceRecorder
{
    /**
     * @return bool true when a row was created or changed
     */
    public function record(
        string $workspaceId,
        int $productId,
        LocalizedProductField $field,
        string $locale,
        LocalizedValueOrigin $origin,
        ?string $sourceLocale,
        ?string $sourceHash,
        ?int $actorId,
        ?string $aiSuggestionId,
        bool $valueChanged,
    ): bool {
        $row = $this->find($workspaceId, $productId, $field, $locale);

        if ($row === null) {
            try {
                ProductLocalizedValueProvenance::withoutWorkspaceScope()->create(
                    $this->attributes($workspaceId, $productId, $field, $locale, $origin, $sourceLocale, $sourceHash, $actorId, $aiSuggestionId),
                );

                return true;
            } catch (UniqueConstraintViolationException) {
                // Another writer created the row between our read and insert: update it instead.
                $row = $this->find($workspaceId, $productId, $field, $locale);
                if ($row === null) {
                    throw new \LogicException('Provenance row vanished after a unique violation.');
                }
            }
        }

        $row->fill([
            'origin' => $origin,
            'source_locale' => $sourceLocale,
            'source_hash' => $sourceHash,
            'confirmed_by_user_id' => $actorId,
            'ai_suggestion_id' => $aiSuggestionId,
        ]);

        if (! $row->isDirty() && ! $valueChanged) {
            return false;
        }

        $row->confirmed_at = $actorId !== null ? now() : null;
        $row->save();

        return true;
    }

    public function remove(string $workspaceId, int $productId, LocalizedProductField $field, string $locale): bool
    {
        return ProductLocalizedValueProvenance::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('product_id', $productId)
            ->where('field', $field->value)
            ->where('locale', $locale)
            ->delete() > 0;
    }

    private function find(string $workspaceId, int $productId, LocalizedProductField $field, string $locale): ?ProductLocalizedValueProvenance
    {
        return ProductLocalizedValueProvenance::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('product_id', $productId)
            ->where('field', $field->value)
            ->where('locale', $locale)
            ->lockForUpdate()
            ->first();
    }

    /** @return array<string, mixed> */
    private function attributes(
        string $workspaceId,
        int $productId,
        LocalizedProductField $field,
        string $locale,
        LocalizedValueOrigin $origin,
        ?string $sourceLocale,
        ?string $sourceHash,
        ?int $actorId,
        ?string $aiSuggestionId,
    ): array {
        return [
            'workspace_id' => $workspaceId,
            'product_id' => $productId,
            'field' => $field,
            'locale' => $locale,
            'origin' => $origin,
            'source_locale' => $sourceLocale,
            'source_hash' => $sourceHash,
            'confirmed_by_user_id' => $actorId,
            'confirmed_at' => $actorId !== null ? now() : null,
            'ai_suggestion_id' => $aiSuggestionId,
        ];
    }
}
