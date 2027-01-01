<?php

namespace App\Services\Ai\Attributes;

use App\Enums\AttributeDataType;
use App\Enums\CharacteristicState;
use App\Enums\ProductLifecycleStatus;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductCharacteristic;
use App\Models\ProductType;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\ProductImport\ProductImportApplyContext;
use App\Services\ProductStructure\CategoryByName;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Fields\MeasureUnits;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;

/**
 * What a search has found is kept here with its sources, shown to a person and put into cards. Only a proven value is put by the
 * common button, only into an empty field, and it can be taken back. What a person has said is never changed by a search.
 */
final class CharacteristicRegister
{
    public const int CHECKED = 2000;

    private const int CHUNK = 500;

    /** The level of a field that is left to the shop because a model says so. */
    private const string GUESSED = 'of_the_shop';

    /** The part of the characteristics that are not required a ready card has (ADR-097). */
    private const float OTHERS = 0.9;

    public function __construct(
        private readonly AttributeFields $fields,
        private readonly CharacteristicCard $card,
        private readonly ValueMatcher $matcher,
        private readonly WorkspaceAuthorization $authorization,
    ) {}

    /** Keeps the result of a search. A search that was stopped half-way says nothing about what it has not found. */
    public function save(Workspace $workspace, int $productId, AttributeReport $report): void
    {
        $identity = $report->subject->productId === null ? $this->identities($workspace, [$productId])[$productId] : $report->subject->identity();
        $places = $this->card->places($workspace, [...array_keys($report->findings), ...$report->ofTheShop], [$productId])[$productId] ?? [];
        DB::transaction(function () use ($workspace, $productId, $report, $places, $identity): void {
            // The card became a card of other goods while the pages were read: what they say is not about it.
            Product::withoutWorkspaceScope()->whereKey($productId)->lockForUpdate()->first(['id']);
            if ($this->identities($workspace, [$productId])[$productId] !== $identity) {
                return;
            }
            $kept = ProductCharacteristic::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('product_id', $productId)->lockForUpdate()->get()->keyBy('field_definition_id');
            foreach ($report->findings as $code => $finding) {
                $place = $places[$code] ?? null;
                $row = $place === null ? null : ($kept[$place['definition']] ?? new ProductCharacteristic);
                $state = match (true) {
                    $finding->isConfirmed() => CharacteristicState::Proven,
                    $finding->candidates !== [] || $finding->unusable !== [] || $finding->chosen !== null => CharacteristicState::Doubtful,
                    default => CharacteristicState::Missing,
                };
                if ($row === null || self::isAnswered($row) || ($report->stopped !== null && $state === CharacteristicState::Missing)) {
                    continue;
                }
                if ($state === CharacteristicState::Missing && $row->identity === $identity && in_array($row->state, [CharacteristicState::Proven, CharacteristicState::Doubtful], true)) {
                    // The pages of this search say nothing about it. That does not disprove what an earlier one has found with its sources.
                    $row->update(['searched_at' => now()]);

                    continue;
                }
                // Without a proof enough the best supported value is only offered in the question.
                $value = $finding->value ?? $finding->policies[AttributeConsensus::BEST_SUPPORTED]['value'] ?? $finding->chosen;
                $evidence = self::evidence($finding, $value);
                $ofFiles = array_values(array_filter($row->candidates ?? [], static fn (array $candidate): bool => array_filter($candidate['sources'] ?? [], static fn (array $source): bool => isset($source['file'])) !== []));
                if ($ofFiles !== []) {
                    // A file said something before the search: it stays a source, and a proof it contradicts is a question again.
                    $definition = FieldDefinition::withoutWorkspaceScope()->findOrFail($place['definition']);
                    $isDisputed = $value === null || array_any($ofFiles, static fn (array $candidate): bool => self::contradicts($definition, (string) $candidate['value'], (string) $value));
                    $state = $state === CharacteristicState::Proven && ! $isDisputed ? $state : CharacteristicState::Doubtful;
                    $value ??= $ofFiles[0]['value'];
                    $evidence = [...$evidence, ...$ofFiles];
                }
                if (self::isText($place['type'])) {
                    // Texts are compared in small letters and kept as the page wrote them.
                    $value = array_column($finding->candidates, 'shown', 'value')[$value] ?? $value;
                }
                $row->fill([
                    'workspace_id' => $workspace->id, 'product_id' => $productId, 'field_definition_id' => $place['definition'], 'state' => $state,
                    'value' => $value, 'level' => $finding->level->value, 'proven_by' => $state === CharacteristicState::Proven ? $report->provenBy[$code] ?? null : null, 'identity' => $identity,
                    'candidates' => $evidence, 'searched_at' => now(),
                ])->save();
            }
            // The time of delivery says nothing about the goods: the shop keeps it itself, and a card is not incomplete without it.
            foreach (array_intersect_key($places, array_flip($report->ofTheShop)) as $place) {
                $row = $kept[$place['definition']] ?? new ProductCharacteristic;
                if (! self::isAnswered($row)) {
                    $row->fill(['workspace_id' => $workspace->id, 'product_id' => $productId, 'field_definition_id' => $place['definition'], 'state' => CharacteristicState::NotApplicable, 'level' => self::GUESSED, 'searched_at' => now()])->save();
                }
            }
        });
    }

    /**
     * @return array{
     *     total: int, checked: int, ready: int, automatic: int, unsourced: int, empty: int, unsearched: int,
     *     required: int, required_done: int, judged: int, agreed: int,
     *     products: list<array<string, mixed>>, proposals: list<array<string, mixed>>, questions: array<string, array{field: AttributeField, rows: list<array<string, mixed>>}>, changes: list<array<string, mixed>>
     * } `empty` counts products without a set of their own, `unsourced` ready ones with a value nobody can say the source of,
     * `automatic` ready ones without a single answer of a person, `judged` found values a person has checked, `agreed` those that were right
     */
    public function read(Workspace $workspace): array
    {
        $result = ['total' => $this->products($workspace)->count(), 'checked' => 0, 'ready' => 0, 'automatic' => 0, 'unsourced' => 0, 'empty' => 0, 'unsearched' => 0, 'required' => 0, 'required_done' => 0, 'judged' => 0, 'agreed' => 0, 'products' => [], 'proposals' => [], 'questions' => [], 'changes' => []];
        $types = ProductType::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->get()->keyBy('id');
        $lists = [];
        foreach ($this->products($workspace)->latest('id')->limit(self::CHECKED)->with(['category', 'brand'])->get(['id', 'sku', 'barcode_ean', 'name', 'product_type_id', 'category_id', 'brand_id'])->chunk(self::CHUNK) as $products) {
            $ids = $products->modelKeys();
            foreach ($products->pluck('product_type_id')->unique() as $typeId) {
                $lists[$typeId] ??= isset($types[$typeId]) ? array_column($this->fields->of($types[$typeId]), null, 'code') : [];
            }
            $codes = array_values(array_unique(array_merge(...array_map(array_keys(...), array_values(array_intersect_key($lists, $products->pluck('product_type_id')->flip()->all()))))));
            $places = $this->card->places($workspace, $codes, $ids);
            $rows = ProductCharacteristic::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('product_id', $ids)->get()->groupBy('product_id')->map->keyBy('field_definition_id');
            $proven = $products->filter(static fn (Product $product): bool => (bool) $rows->get($product->id)?->contains('state', CharacteristicState::Proven));
            $identities = self::identitiesOf($workspace, $proven);
            foreach ($products as $product) {
                $this->readOne($identities[$product->id] ?? '', $product, $types->get($product->product_type_id), $lists[$product->product_type_id], $places[$product->id] ?? [], $rows->get($product->id), $result);
            }
        }
        usort($result['products'], static fn (array $a, array $b): int => $a['is_empty'] <=> $b['is_empty']);
        uasort($result['questions'], static fn (array $a, array $b): int => [$b['field']->required, count($b['rows'])] <=> [$a['field']->required, count($a['rows'])]);

        return $result;
    }

    /**
     * Puts proven values into empty fields.
     *
     * @param  list<string>|null  $rowIds  null means every proven value
     * @return int values that were put
     */
    public function write(User $actor, Workspace $workspace, ?array $rowIds = null): int
    {
        $this->authorize($actor, $workspace);
        $count = 0;
        foreach ($this->read($workspace)['proposals'] as $proposal) {
            $count += (int) (($rowIds === null || in_array($proposal['row'], $rowIds, true)) && $this->put($workspace, $proposal['row'], $proposal['value'], $proposal['place'], $proposal['proven_by']));
        }

        return $count;
    }

    /** A person says which value is right: one of the found ones, one typed by hand, or the one that stands in the card. */
    public function decide(User $actor, Workspace $workspace, int $productId, string $code, string $value): void
    {
        $this->authorize($actor, $workspace);
        [$field, $place] = $this->fieldOf($workspace, $productId, $code);
        $value = trim($field->options[$value] ?? $value);
        $value = ($value !== '' && self::isText($field->type) ? $value : $this->matcher->match($field, $value)) ?? throw ValidationException::withMessages(['value' => __('characteristics_page.wrong_value')]);
        DB::transaction(function () use ($actor, $workspace, $productId, $place, $value): void {
            $row = $this->row($workspace, $productId, $place['definition']);
            $row->fill(['state' => CharacteristicState::Decided, 'value' => $value, 'decided_by_user_id' => $actor->id])->save();
            if ($place['value'] !== $value && ! $this->put($workspace, $row->id, $value, $place)) {
                throw ValidationException::withMessages(['value' => __('characteristics_page.changed_meanwhile')]);
            }
        });
    }

    /**
     * Fills empty characteristics of a product from a file, which becomes the source of each value. A value about safety and a value that
     * contradicts what is already known are not written: they become questions, and the file is one of the sources shown.
     *
     * @param  array<string, string>  $values  code of a field => value in the unit of the field
     * @param  string  $file  name of the file and the row, shown as the source
     * @param  array<string, string>  $stamps  code of a field => ProductImportApplyContext::stampOfField() at the time the file was read
     * @return array{filled: list<string>, asked: list<string>, different: list<string>, foreign: list<string>, unknown: list<string>, changed: list<string>} names of the characteristics; `different` are answered otherwise, `foreign` are not in the set of the product
     */
    public function fillFromFile(User $actor, Workspace $workspace, int $productId, array $values, string $file, array $stamps = []): array
    {
        $this->authorize($actor, $workspace);
        $product = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->with('productType')->findOrFail($productId);
        $fields = $product->productType === null ? [] : array_column($this->fields->of($product->productType), null, 'code');
        $places = $this->card->places($workspace, array_map(strval(...), array_keys($values)), [$productId])[$productId] ?? [];
        $definitions = FieldDefinition::withoutWorkspaceScope()->whereKey(array_column($places, 'definition'))->get()->keyBy('code');
        $done = ['filled' => [], 'asked' => [], 'different' => [], 'foreign' => [], 'unknown' => [], 'changed' => []];
        foreach ($values as $code => $given) {
            $field = $fields[$code] ?? null;
            $place = $places[$code] ?? null;
            $definition = $definitions[$code] ?? null;
            if ($definition !== null && isset($stamps[$code]) && $stamps[$code] !== ProductImportApplyContext::stampOfField($definition)) {
                $done['changed'][] = $field?->label ?? (string) $code;

                continue;
            }
            if ($field === null || $place === null || $definition === null) {
                $done['foreign'][] = $field?->label ?? $definition?->localizedLabel(app()->getLocale()) ?? (string) $code;

                continue;
            }
            $value = self::isText($field->type) ? $given : $this->matcher->matchAnyLanguage($definition, $given);
            if ($value === null) {
                $done['unknown'][] = $field->label;

                continue;
            }
            if ($place['value'] !== null) {
                $done['different'] = self::contradicts($definition, $place['value'], $value) ? [...$done['different'], $field->label] : $done['different'];

                continue;
            }
            try {
                $result = DB::transaction(function () use ($actor, $workspace, $productId, $place, $definition, $value, $given, $file): ?string {
                    $row = $this->row($workspace, $productId, $place['definition']);
                    if (self::isAnswered($row)) {
                        return $row->state === CharacteristicState::Decided && $row->value === $value ? null : 'different';
                    }
                    $isKnownOtherwise = array_any($row->candidates ?? [], static fn (array $candidate): bool => ($candidate['usable'] ?? false) && self::contradicts($definition, (string) $candidate['value'], $value));
                    // Many files have a zero where nobody knows the weight or the size.
                    $isZero = $definition->isNumeric() && (float) $value === 0.0 && $definition->measureUnit() !== null;
                    if ($definition->is_safety || $isKnownOtherwise || $isZero) {
                        return $this->ask($row, $definition, $value, $given, $file) ? 'asked' : null;
                    }
                    $row->fill(['state' => CharacteristicState::Decided, 'value' => $value, 'decided_by_user_id' => $actor->id, 'candidates' => self::withFile($row->candidates ?? [], $value, $given, $file)])->save();

                    return $this->put($workspace, $row->id, $value, $place) ? 'filled' : throw new RuntimeException('The card has changed meanwhile.');
                });
            } catch (RuntimeException $exception) {
                if ($exception instanceof PDOException && ! $exception instanceof UniqueConstraintViolationException) {
                    throw $exception;
                }
                $result = 'changed';
            }
            if ($result !== null) {
                $done[$result][] = $field->label;
            }
        }

        return $done;
    }

    /**
     * What a file can still tell about products, so that a person sees before the writing what will really happen.
     *
     * @param  array<int, list<string>>  $claims  product => codes of the characteristics the file names
     * @param  string  $file  name of the file: what it has asked already is not counted again
     * @return array<int, array{open: list<string>, foreign: list<string>}> `open` have no answer yet, `foreign` are not in the set of the product
     */
    public function openOf(Workspace $workspace, array $claims, string $file): array
    {
        $result = $lists = [];
        foreach (array_chunk(array_keys($claims), self::CHUNK) as $ids) {
            $products = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($ids)->with('productType')->get();
            $places = $this->card->places($workspace, array_map(strval(...), array_values(array_unique(array_merge(...array_values(array_intersect_key($claims, array_flip($ids))))))), $ids);
            $rows = ProductCharacteristic::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('product_id', $ids)->get()->groupBy('product_id')->map->keyBy('field_definition_id');
            foreach ($products as $product) {
                $fields = $lists[$product->product_type_id] ??= $product->productType === null ? [] : array_flip(array_column($this->fields->of($product->productType), 'code'));
                $result[$product->id] = ['open' => [], 'foreign' => []];
                foreach ($claims[$product->id] as $code) {
                    $place = $places[$product->id][$code] ?? null;
                    $row = $place === null ? null : $rows->get($product->id)?->get($place['definition']);
                    $isAnswered = $place !== null && ($place['value'] !== null || ($row !== null && self::isAnswered($row))
                        || array_any($row?->candidates ?? [], static fn (array $candidate): bool => array_any($candidate['sources'] ?? [], static fn (array $source): bool => str_starts_with((string) ($source['file'] ?? ''), $file.', '))));
                    if (! isset($fields[$code]) || $place === null) {
                        $result[$product->id]['foreign'][] = (string) $code;
                    } elseif (! $isAnswered) {
                        $result[$product->id]['open'][] = (string) $code;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Values of a file a person has to confirm, for a product that has just been made from the file.
     *
     * @param  array<string, string>  $values  code of a field => value
     * @return list<string> names of the characteristics
     */
    public function askFromFile(User $actor, Workspace $workspace, int $productId, array $values, string $file): array
    {
        $this->authorize($actor, $workspace);
        $places = $this->card->places($workspace, array_map(strval(...), array_keys($values)), [$productId])[$productId] ?? [];
        $asked = [];
        foreach (FieldDefinition::withoutWorkspaceScope()->whereKey(array_column($places, 'definition'))->get() as $definition) {
            $given = $values[$definition->code];
            $value = self::isText($definition->data_type->value) ? $given : $this->matcher->matchAnyLanguage($definition, $given);
            if ($value !== null && $this->ask($this->row($workspace, $productId, (string) $definition->id), $definition, $value, $given, $file)) {
                $asked[] = $definition->localizedLabel(app()->getLocale());
            }
        }

        return $asked;
    }

    /** False when the same file has already said the same. What is proven stays proven while the file agrees with it. */
    private function ask(ProductCharacteristic $row, FieldDefinition $definition, string $value, string $given, string $file): bool
    {
        $isAgreed = $row->state === CharacteristicState::Proven && ! self::contradicts($definition, (string) $row->value, $value);
        $candidates = self::withFile($row->candidates ?? [], $value, $given, $file);
        if ($candidates === ($row->candidates ?? [])) {
            return false;
        }

        return $row->fill(['state' => $isAgreed ? CharacteristicState::Proven : CharacteristicState::Doubtful, 'value' => $row->value ?? $value, 'candidates' => $candidates])->save();
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array<string, mixed>>
     */
    private static function withFile(array $candidates, string $value, string $given, string $file): array
    {
        $source = ['url' => '', 'file' => $file, 'quote' => $given, 'verified' => true];
        foreach ($candidates as $i => $candidate) {
            if ((string) $candidate['value'] !== $value) {
                continue;
            }
            $sources = $candidate['sources'] ?? [];
            if (! in_array($file, array_column($sources, 'file'), true)) {
                $candidates[$i] = [...$candidate, 'usable' => true, 'sources' => array_slice([$source, ...$sources], 0, 5)];
            }

            return $candidates;
        }

        return [['value' => $value, 'shown' => $given, 'usable' => true, 'sources' => [$source]], ...$candidates];
    }

    /** Numbers may differ by the tolerance of the field, which is none for data about safety. */
    private static function contradicts(FieldDefinition $definition, string $one, string $other): bool
    {
        return match (true) {
            is_numeric($one) && is_numeric($other) => MeasureUnits::differencePercent((float) $one, (float) $other) > $definition->automaticTolerancePercent(),
            self::isText($definition->data_type->value) => ValueMatcher::plain($one) !== ValueMatcher::plain($other),
            default => $one !== $other,
        };
    }

    /** The characteristic makes no sense for this product, or for every product of the same type of goods, now and later. */
    public function exempt(User $actor, Workspace $workspace, int $productId, string $code, bool $forType = false): int
    {
        $this->authorize($actor, $workspace);
        [, $place] = $this->fieldOf($workspace, $productId, $code);
        $typeId = $forType ? ($this->typesOf($workspace, [$productId])[$productId]['id'] ?? null) : null;
        if ($typeId === null) {
            $this->row($workspace, $productId, $place['definition'])->fill(['state' => CharacteristicState::NotApplicable, 'level' => null, 'decided_by_user_id' => $actor->id])->save();

            return 1;
        }
        ProcessVersions::of(NameSettings::class)->amend($actor, $workspace, static fn (array $settings): array => [
            ...$settings,
            'types' => array_map(static fn (array $row): array => $row['id'] === $typeId ? [...$row, 'without' => [...$row['without'] ?? [], $code]] : $row, $settings['types']),
        ]);

        return $this->applyRules($workspace, $this->products($workspace)->latest('id')->limit(self::CHECKED)->pluck('id')->map(intval(...))->all());
    }

    /**
     * Marks what the types of goods in the dictionary go without. Called for new products before they are searched.
     *
     * @param  list<int>  $productIds
     */
    public function applyRules(Workspace $workspace, array $productIds): int
    {
        $count = 0;
        foreach (array_chunk($productIds, self::CHUNK) as $ids) {
            $without = array_filter(array_map(static fn (?array $type): array => $type['without'] ?? [], $this->typesOf($workspace, $ids)));
            if ($without === []) {
                continue;
            }
            $places = $this->card->places($workspace, array_values(array_unique(array_merge(...array_values($without)))), array_keys($without));
            foreach ($without as $productId => $codes) {
                foreach (array_intersect_key($places[$productId] ?? [], array_flip($codes)) as $place) {
                    $row = $this->row($workspace, $productId, $place['definition']);
                    if (! self::isAnswered($row)) {
                        $row->fill(['state' => CharacteristicState::NotApplicable, 'level' => null])->save();
                        $count++;
                    }
                }
            }
        }

        return $count;
    }

    /**
     * What a search has to look for: the characteristics of the type without those that make no sense or are answered.
     *
     * @return list<AttributeField>
     */
    public function toSearch(Workspace $workspace, Product $product): array
    {
        $type = $product->productType;
        $fields = $type === null ? [] : $this->fields->of($type);
        $places = $this->card->places($workspace, array_column($fields, 'code'), [(int) $product->id])[(int) $product->id] ?? [];
        $closed = ProductCharacteristic::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('product_id', $product->id)
            ->get()->filter(self::isAnswered(...))->pluck('field_definition_id')->flip();

        return array_values(array_filter($fields, static fn (AttributeField $field): bool => isset($places[$field->code]) && ! isset($closed[$places[$field->code]['definition']])));
    }

    /** Takes back what was put, and a decision of a person. A value somebody has changed since stays. */
    public function undo(User $actor, Workspace $workspace, string $rowId): bool
    {
        $this->authorize($actor, $workspace);

        return DB::transaction(function () use ($workspace, $rowId): bool {
            $row = ProductCharacteristic::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->lockForUpdate()->findOrFail($rowId);
            $written = $row->written;
            if ($written !== null) {
                $place = [...$written['place'], 'value' => $written['after']];
                if (! ($written['before'] === null ? $this->card->clear($workspace, $place) : $this->card->put($workspace, $place, $written['before']))) {
                    return false;
                }
            }
            $byPerson = in_array($row->state, [CharacteristicState::NotApplicable, CharacteristicState::Decided], true);
            $row->update(['written' => null, 'decided_by_user_id' => null, ...($byPerson ? ['state' => ($row->candidates ?? []) === [] ? CharacteristicState::Missing : CharacteristicState::Doubtful] : [])]);

            return true;
        });
    }

    /** @return Builder<Product> products of sources, and those a file has said something about */
    public function products(Workspace $workspace): Builder
    {
        return Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('lifecycle_status', '!=', ProductLifecycleStatus::Archived)
            ->where(static fn (Builder $query) => $query->whereNotNull('data_source_id')->orWhereExists(static fn ($rows) => $rows->from('product_characteristics')->whereColumn('product_characteristics.product_id', 'products.id')));
    }

    /**
     * @param  array<string, AttributeField>  $fields
     * @param  array<string, array<string, mixed>>  $places
     * @param  Collection<string, ProductCharacteristic>|null  $rows
     * @param  array<string, mixed>  $result
     */
    private function readOne(string $identity, Product $product, ?ProductType $type, array $fields, array $places, mixed $rows, array &$result): void
    {
        $about = ['id' => (int) $product->id, 'sku' => (string) $product->sku, 'name' => (string) $product->name];
        $counts = ['required' => 0, 'required_done' => 0, 'other' => 0, 'other_done' => 0, 'unsourced' => 0, 'by_person' => 0];
        $isSearched = false;
        $missing = $units = [];
        foreach ($fields as $code => $field) {
            $place = $places[$code] ?? null;
            $row = $place === null ? null : $rows?->get($place['definition']);
            $isSearched = $isSearched || $row?->searched_at !== null;
            if ($row?->written !== null || in_array($row?->state, [CharacteristicState::Decided, CharacteristicState::NotApplicable], true)) {
                $result['changes'][] = [...$about, 'row' => $row->id, 'field' => $field->label, 'state' => $row->state, 'before' => self::shown($field, $row->written['before'] ?? null), 'after' => self::shown($field, $row->written['after'] ?? null)];
            }
            if ($row?->state === CharacteristicState::NotApplicable) {
                $counts['by_person'] += (int) ($row->decided_by_user_id !== null);

                continue;
            }
            $kind = $field->required ? 'required' : 'other';
            $counts[$kind]++;
            $now = $place['value'] ?? null;
            $isSourced = $now !== null && $row !== null && $row->value === $now && ($row->state === CharacteristicState::Decided || ($row->state === CharacteristicState::Proven && ! AttributeSubject::areOtherGoods((string) $row->identity, $identity)));
            $counts[$kind.'_done'] += (int) ($now !== null);
            $counts['unsourced'] += (int) ($now !== null && ! $isSourced);
            if ($row?->state === CharacteristicState::Decided) {
                $counts['by_person']++;
                $found = array_find($row->candidates ?? [], static fn (array $candidate): bool => $candidate['offered'] ?? false);
                $result['judged'] += (int) ($found !== null);
                $result['agreed'] += (int) ($found !== null && in_array($row->value, [$found['value'], $found['shown']], true));
            }
            if ($now === null) {
                $missing[$code] = $field->label;
                $units[$code] = $field->unit;
            }
            if ($isSourced || $row === null) {
                continue;
            }
            $item = [...$about, 'row' => $row->id, 'code' => $code, 'field' => $field->label, 'value' => $row->value, 'shown' => self::shown($field, $row->value), 'level' => $row->level, 'now' => self::shown($field, $now), 'candidates' => $row->candidates ?? [], 'place' => $place];
            // Rules, settings or the goods themselves have changed since: the value is offered, a person or a new search confirms it.
            $item['proven_by'] = $row->state === CharacteristicState::Proven && $row->identity === $identity && $row->proven_by === ProofRules::of($field) ? $row->proven_by : null;
            if ($item['proven_by'] !== null && $now === null) {
                $result['proposals'][] = $item;
            } elseif ($row->state === CharacteristicState::Proven || ($now === null && ($field->required || $row->state === CharacteristicState::Doubtful))) {
                $result['questions'][$code] ??= ['field' => $field, 'rows' => []];
                $result['questions'][$code]['rows'][] = $item;
            }
        }
        // The common type of the platform has a colour and a material for everything: it is no set made for these goods.
        $isEmpty = $fields === [] || $type === null || $type->is_default;
        $isReady = ! $isEmpty && $counts['required_done'] === $counts['required'] && $counts['other_done'] >= $counts['other'] * self::OTHERS;
        $result['checked']++;
        $result['empty'] += (int) $isEmpty;
        $result['ready'] += (int) ($isReady && $counts['unsourced'] === 0);
        $result['automatic'] += (int) ($isReady && $counts['unsourced'] === 0 && $counts['by_person'] === 0);
        if (! $isEmpty) {
            $result['required'] += $counts['required'];
            $result['required_done'] += $counts['required_done'];
        }
        $result['unsourced'] += (int) ($isReady && $counts['unsourced'] > 0);
        $result['unsearched'] += (int) (! $isEmpty && ! $isSearched);
        $result['products'][] = [...$about, 'category' => $product->category?->name, 'type' => $isEmpty ? null : ($type->localized_labels[app()->getLocale()] ?? array_values($type->localized_labels ?? [])[0] ?? $type->code), ...$counts, 'is_empty' => $isEmpty, 'is_ready' => $isReady && $counts['unsourced'] === 0, 'is_searched' => $isSearched, 'missing' => $missing, 'units' => $units, 'type_id' => $isEmpty ? null : (string) $type->id, 'barcode' => (string) $product->barcode_ean, 'brand' => $product->brand?->name];
    }

    /** A person has answered, or a rule of a person. What the model takes for a field of the shop is only a guess and is asked again. */
    private static function isAnswered(ProductCharacteristic $row): bool
    {
        return $row->state === CharacteristicState::Decided || ($row->state === CharacteristicState::NotApplicable && $row->level !== self::GUESSED);
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, string> product => the goods it is now, see AttributeSubject::identity()
     */
    private function identities(Workspace $workspace, array $productIds): array
    {
        return self::identitiesOf($workspace, Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($productIds)->with('brand')->get(['id', 'name', 'barcode_ean', 'brand_id']));
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array<int, string>
     */
    private static function identitiesOf(Workspace $workspace, Collection $products): array
    {
        $codes = AttributeSubject::codesOf((string) $workspace->id, $products->modelKeys());

        return $products->mapWithKeys(static fn (Product $product): array => [(int) $product->id => (new AttributeSubject($product->name, $product->brand?->name, $product->barcode_ean, $codes[$product->id] ?? null))->identity()])->all();
    }

    private static function isText(string $type): bool
    {
        return in_array($type, [AttributeDataType::Text->value, AttributeDataType::LongText->value], true);
    }

    private static function shown(AttributeField $field, ?string $value): ?string
    {
        return $value === null ? null : ($field->options[$value] ?? $value);
    }

    /**
     * @param  array{target: string, id: int, binding: string, type: string, value: string|null}  $place
     * @param  string|null  $provenBy  the proof on which a value is put without a decision of a person: it must still be there
     */
    private function put(Workspace $workspace, string $rowId, string $value, array $place, ?string $provenBy = null): bool
    {
        return DB::transaction(function () use ($workspace, $rowId, $value, $place, $provenBy): bool {
            $row = ProductCharacteristic::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->lockForUpdate()->findOrFail($rowId);
            if ($provenBy !== null && ($row->state !== CharacteristicState::Proven || $row->value !== $value || $row->proven_by !== $provenBy)) {
                return false;
            }
            if ($provenBy !== null) {
                Product::withoutWorkspaceScope()->whereKey($row->product_id)->lockForUpdate()->first(['id']);
                if ($this->identities($workspace, [(int) $row->product_id])[(int) $row->product_id] !== $row->identity) {
                    return false;
                }
            }
            if (! $this->card->put($workspace, $place, $value)) {
                return false;
            }

            // A second correction goes back to what stood there before the first one.
            return $row->update(['written' => ['place' => $place, 'before' => $row->written === null ? $place['value'] : $row->written['before'], 'after' => $value]]);
        });
    }

    /** @return array{AttributeField, array<string, mixed>} */
    private function fieldOf(Workspace $workspace, int $productId, string $code): array
    {
        $product = $this->products($workspace)->findOrFail($productId);
        $type = ProductType::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->findOrFail($product->product_type_id);
        $field = array_column($this->fields->of($type), null, 'code')[$code] ?? null;
        $place = $this->card->places($workspace, [$code], [$productId])[$productId][$code] ?? null;
        abort_if($field === null || $place === null, 404);

        return [$field, $place];
    }

    private function row(Workspace $workspace, int $productId, string $definitionId): ProductCharacteristic
    {
        return ProductCharacteristic::withoutWorkspaceScope()->firstOrNew(['workspace_id' => $workspace->id, 'product_id' => $productId, 'field_definition_id' => $definitionId]);
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, array<string, mixed>|null> product => row of the dictionary of types
     */
    private function typesOf(Workspace $workspace, array $productIds): array
    {
        return array_map(static fn (array $read): ?array => $read['type'], CategoryByName::in((string) $workspace->id)->read($this->products($workspace)->whereKey($productIds)->get(CategoryByName::COLUMNS)));
    }

    /** @return list<array{value: string, shown: string, usable: bool, offered: bool, sources: list<array{url: string, quote: string, verified: bool, other_part?: bool}>}> */
    private static function evidence(AttributeFinding $finding, ?string $offered): array
    {
        $source = static fn (array $source): array => ['url' => $source['url'], 'quote' => mb_substr((string) $source['quote'], 0, 300), 'verified' => ($source['proof'] ?? null) === AttributeConsensus::VERIFIED,
            ...(($source['proof'] ?? null) === AttributeConsensus::UNNAMED ? ['other_part' => true] : [])];

        // What was checked on its page comes first: only so many sources are kept.
        $sources = static function (array $candidate) use ($source): array {
            $sources = array_map($source, $candidate['sources']);
            usort($sources, static fn (array $a, array $b): int => $b['verified'] <=> $a['verified']);

            return $sources;
        };

        return [
            ...array_map(static fn (array $candidate): array => ['value' => (string) $candidate['value'], 'shown' => (string) $candidate['shown'], 'usable' => $candidate['sites'] !== [], 'offered' => (string) $candidate['value'] === $offered, 'sources' => array_slice($sources($candidate), 0, 5)], array_slice($finding->candidates, 0, 6)),
            ...array_map(static fn (array $item): array => ['value' => (string) $item['value'], 'shown' => (string) $item['value'], 'usable' => false, 'sources' => [$source($item)]], array_slice($finding->unusable, 0, 4)),
        ];
    }

    private function authorize(User $actor, Workspace $workspace): void
    {
        if (! $this->authorization->allows($actor, $workspace, WorkspacePermissions::MANAGE_PRODUCTS)) {
            throw new AuthorizationException;
        }
    }
}
