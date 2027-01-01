<?php

namespace App\Services\Sources\Odoo\Write;

use App\Models\SourceRecord;
use App\Services\Sources\Records\SourceRecordHasher;
use App\Services\Sources\Records\SourceRecordInput;

final class OdooWriteBackEchoSuppressor
{
    public function __construct(
        private readonly OdooWriteOperationRepository $operations,
        private readonly SourceRecordHasher $hasher,
    ) {}

    public function apply(SourceRecord $existing, SourceRecordInput $incoming): SourceRecordInput
    {
        if (! $this->shouldSuppress($existing, $incoming)) {
            return $incoming;
        }

        return $incoming->withSuppressChangeOutcome(true);
    }

    private function shouldSuppress(SourceRecord $existing, SourceRecordInput $incoming): bool
    {
        $previous = is_array($existing->source_snapshot) ? $existing->source_snapshot : [];
        $oldSignificant = array_intersect_key($previous, $incoming->significantFields);
        $newSignificant = $incoming->significantFields;

        $diffKeys = [];
        foreach ($newSignificant as $key => $value) {
            $oldValue = $oldSignificant[$key] ?? null;
            if ($oldValue !== $value) {
                $diffKeys[] = $key;
            }
        }

        foreach ($oldSignificant as $key => $value) {
            if (! array_key_exists($key, $newSignificant) && $value !== null) {
                $diffKeys[] = $key;
            }
        }

        $diffKeys = array_values(array_unique($diffKeys));

        if ($diffKeys !== ['name']) {
            return false;
        }

        $newName = $newSignificant['name'] ?? null;
        if (! is_string($newName) || $newName === '') {
            return false;
        }

        $match = $this->operations->findOwnWriteNameMatch(
            (string) $existing->workspace_id,
            (string) $existing->id,
            $newName,
        );

        return $match !== null;
    }

    /**
     * @param  array<string, mixed>  $previousSignificant
     * @param  array<string, mixed>  $newSignificant
     */
    public function onlyNameDiffers(array $previousSignificant, array $newSignificant): bool
    {
        $diffKeys = [];
        foreach ($newSignificant as $key => $value) {
            if (($previousSignificant[$key] ?? null) !== $value) {
                $diffKeys[] = $key;
            }
        }

        return $diffKeys === ['name'];
    }
}
