<?php

namespace App\Services\Fields;

use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Models\FieldDefinition;
use App\Models\Workspace;
use App\Models\WorkspaceImportAlias;
use App\Support\CanonicalRegistry\CanonicalRegistryReader;
use App\Support\Fields\FieldDefinitionTitleNormalizer;
use Illuminate\Validation\ValidationException;

final class FieldDefinitionDuplicateGuard
{
    public function __construct(private readonly CanonicalRegistryReader $canonicalRegistry) {}

    /**
     * @return list<array{code: string, label: string}>
     */
    public function similarFields(array $localizedLabels, ?string $excludeDefinitionId = null): array
    {
        $needles = $this->normalizedTitleNeedles($localizedLabels);
        if ($needles === []) {
            return [];
        }

        $similar = [];
        $candidates = FieldDefinition::query()
            ->when($excludeDefinitionId !== null, fn ($q) => $q->whereKeyNot($excludeDefinitionId))
            ->get();

        foreach ($candidates as $definition) {
            foreach ($this->normalizedTitleNeedles($definition->localized_labels ?? []) as $candidateNeedle) {
                foreach ($needles as $needle) {
                    if ($this->titlesAreSimilar($needle, $candidateNeedle)) {
                        $similar[$definition->id] = [
                            'code' => $definition->code,
                            'label' => $definition->localizedLabel('uk'),
                        ];
                        break 2;
                    }
                }
            }
        }

        return array_slice(array_values($similar), 0, 5);
    }

    public function assertCreateAllowed(
        Workspace $workspace,
        AttributeScope $scope,
        string $code,
        array $localizedLabels,
        bool $confirmDistinctField,
    ): void {
        $this->assertCodeFormat($scope, $code);

        $archived = FieldDefinition::withoutWorkspaceScope()
            ->where('code', $code)
            ->when(
                $scope === AttributeScope::PlatformLibrary,
                fn ($q) => $q->whereNull('workspace_id')->where('scope', AttributeScope::PlatformLibrary),
                fn ($q) => $q->where('workspace_id', $workspace->id)->where('scope', AttributeScope::WorkspaceCustom),
            )
            ->first();

        if ($archived !== null && $archived->status === AttributeStatus::Archived) {
            throw ValidationException::withMessages([
                'code' => "Поле є в архіві ({$archived->localizedLabel('uk')}, код {$archived->code}).",
            ]);
        }

        $existingByCode = FieldDefinition::query()->where('code', $code)->first();
        if ($existingByCode !== null) {
            throw ValidationException::withMessages([
                'code' => "Поле з кодом {$existingByCode->code} вже існує («{$existingByCode->localizedLabel('uk')}»).",
            ]);
        }

        foreach ($this->normalizedTitleNeedles($localizedLabels) as $needle) {
            if ($needle === '') {
                continue;
            }

            $existingByTitle = FieldDefinition::query()->get()->first(function (FieldDefinition $definition) use ($needle): bool {
                foreach ($this->normalizedTitleNeedles($definition->localized_labels ?? []) as $candidate) {
                    if ($candidate !== '' && $candidate === $needle) {
                        return true;
                    }
                }

                return false;
            });

            if ($existingByTitle !== null) {
                throw ValidationException::withMessages([
                    'localized_labels.uk' => "Поле «{$existingByTitle->localizedLabel('uk')}» (код {$existingByTitle->code}) вже існує з такою назвою.",
                ]);
            }
        }

        $this->assertNotCanonical($code, $localizedLabels);
        $this->assertNoImportAliasCollision($workspace, $localizedLabels);

        $similar = $this->similarFields($localizedLabels);
        if ($similar !== [] && ! $confirmDistinctField) {
            $lines = collect($similar)->map(fn (array $row): string => "«{$row['label']}» ({$row['code']})")->implode(', ');
            throw ValidationException::withMessages([
                'confirm_distinct_field' => "Схожі поля: {$lines}. Поставте галочку «Це інше поле», якщо продовжуєте.",
            ]);
        }
    }

    /** Another name of a field that exists: it must not repeat the name of a second one. */
    public function assertNameFree(FieldDefinition $definition, string $label): void
    {
        $needles = $this->normalizedTitleNeedles(['uk' => $label]);
        $same = FieldDefinition::query()->whereKeyNot($definition->id)->get()
            ->first(fn (FieldDefinition $other): bool => array_intersect($needles, $this->normalizedTitleNeedles($other->localized_labels ?? [])) !== []);
        if ($same !== null) {
            throw ValidationException::withMessages(['label' => __('field_card.name_taken', ['code' => $same->code])]);
        }
    }

    private function assertCodeFormat(AttributeScope $scope, string $code): void
    {
        if ($scope === AttributeScope::WorkspaceCustom) {
            if (! preg_match('/^c_[a-z0-9_]{2,60}$/', $code)) {
                throw ValidationException::withMessages([
                    'code' => 'Код поля компанії має формат c_ та містити лише латинські літери, цифри й підкреслення.',
                ]);
            }

            return;
        }

        if (! preg_match('/^[a-z][a-z0-9_]{1,63}$/', $code)) {
            throw ValidationException::withMessages([
                'code' => 'Код бібліотеки платформи має починатися з літери та містити лише латинські літери, цифри й підкреслення.',
            ]);
        }

        if (str_starts_with($code, 'c_')) {
            throw ValidationException::withMessages([
                'code' => 'Коди бібліотеки платформи не можуть починатися з c_.',
            ]);
        }
    }

    /**
     * @param  array{uk?: string, ru?: ?string, en?: ?string}  $localizedLabels
     */
    private function assertNotCanonical(string $code, array $localizedLabels): void
    {
        foreach ($this->canonicalRegistry->fields() as $row) {
            $canonicalCode = $row['internal_code'] ?? '';
            if ($canonicalCode !== '' && $canonicalCode === $code) {
                throw ValidationException::withMessages([
                    'code' => 'Це канонічне поле, його додає розробник через реєстр.',
                ]);
            }

            foreach (['uk_label', 'ru_label', 'canonical_english_name'] as $column) {
                $label = $row[$column] ?? '';
                if ($label === '') {
                    continue;
                }
                $normalizedCanonical = FieldDefinitionTitleNormalizer::normalize($label);
                foreach ($this->normalizedTitleNeedles($localizedLabels) as $needle) {
                    if ($needle !== '' && $needle === $normalizedCanonical) {
                        throw ValidationException::withMessages([
                            'localized_labels.uk' => 'Це канонічне поле, його додає розробник через реєстр.',
                        ]);
                    }
                }
            }
        }

        foreach ($this->canonicalRegistry->aliases() as $row) {
            $alias = $row['alias'] ?? '';
            if ($alias === '') {
                continue;
            }
            $normalizedAlias = FieldDefinitionTitleNormalizer::normalize($alias);
            foreach ($this->normalizedTitleNeedles($localizedLabels) as $needle) {
                if ($needle !== '' && $needle === $normalizedAlias) {
                    throw ValidationException::withMessages([
                        'localized_labels.uk' => 'Це канонічне поле, його додає розробник через реєстр.',
                    ]);
                }
            }

            if (($row['internal_code'] ?? '') === $code) {
                throw ValidationException::withMessages([
                    'code' => 'Це канонічне поле, його додає розробник через реєстр.',
                ]);
            }
        }
    }

    /**
     * @param  array{uk?: string, ru?: ?string, en?: ?string}  $localizedLabels
     */
    private function assertNoImportAliasCollision(Workspace $workspace, array $localizedLabels): void
    {
        $needles = array_filter($this->normalizedTitleNeedles($localizedLabels));
        if ($needles === []) {
            return;
        }

        $aliases = WorkspaceImportAlias::query()
            ->where('workspace_id', $workspace->id)
            ->get();

        foreach ($aliases as $alias) {
            $normalized = FieldDefinitionTitleNormalizer::normalize((string) $alias->alias_name);
            if (in_array($normalized, $needles, true)) {
                throw ValidationException::withMessages([
                    'localized_labels.uk' => "Ця назва збігається з імпорт-аліасом «{$alias->alias_name}» у вашому workspace.",
                ]);
            }
        }
    }

    /**
     * @param  array<string, string|null>  $localizedLabels
     * @return list<string>
     */
    private function normalizedTitleNeedles(array $localizedLabels): array
    {
        $needles = [];
        foreach (['uk', 'ru', 'en'] as $locale) {
            $value = $localizedLabels[$locale] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $needles[] = FieldDefinitionTitleNormalizer::normalize($value);
            }
        }

        return array_values(array_unique($needles));
    }

    private function titlesAreSimilar(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }

        if ($a === $b) {
            return true;
        }

        $lenA = mb_strlen($a);
        $lenB = mb_strlen($b);

        if ($lenA >= 4 && $lenB >= 4 && (str_contains($a, $b) || str_contains($b, $a))) {
            return true;
        }

        if ($lenA >= 5 && $lenB >= 5) {
            return $this->mbLevenshteinDistance($a, $b) <= 2;
        }

        return false;
    }

    private function mbLevenshteinDistance(string $a, string $b): int
    {
        $aChars = mb_str_split($a);
        $bChars = mb_str_split($b);
        $aLen = count($aChars);
        $bLen = count($bChars);

        if ($aLen === 0) {
            return $bLen;
        }

        if ($bLen === 0) {
            return $aLen;
        }

        $matrix = [];
        for ($i = 0; $i <= $aLen; $i++) {
            $matrix[$i][0] = $i;
        }
        for ($j = 0; $j <= $bLen; $j++) {
            $matrix[0][$j] = $j;
        }

        for ($i = 1; $i <= $aLen; $i++) {
            for ($j = 1; $j <= $bLen; $j++) {
                $cost = $aChars[$i - 1] === $bChars[$j - 1] ? 0 : 1;
                $matrix[$i][$j] = min(
                    $matrix[$i - 1][$j] + 1,
                    $matrix[$i][$j - 1] + 1,
                    $matrix[$i - 1][$j - 1] + $cost,
                );
            }
        }

        return $matrix[$aLen][$bLen];
    }
}
