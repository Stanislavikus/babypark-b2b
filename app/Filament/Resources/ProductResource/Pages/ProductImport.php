<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Models\FieldBinding;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ProductImport\ProductImportApplier;
use App\Services\ProductImport\ProductImportApplyPlan;
use App\Services\ProductImport\ProductImportFieldCoercion;
use App\Services\ProductImport\ProductImportWorkbench;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Fields\MeasureUnits;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ProductImport extends ResourcePage implements HasForms
{
    use InteractsWithForms;

    protected static string $resource = ProductResource::class;

    protected string $view = 'filament.resources.product-resource.pages.product-import';

    public ?array $data = [];

    #[Locked]
    public ?string $sourceSessionId = null;

    #[Locked]
    public ?string $sourceUploadSha256 = null;

    #[Locked]
    public ?string $mappingStructureSignature = null;

    #[Locked]
    public ?string $mappingContextFingerprint = null;

    #[Locked]
    public string $sourceFileName = '';

    #[Locked]
    public bool $isCsv = false;

    #[Locked]
    public array $sheetOptions = [];

    #[Locked]
    public array $headers = [];

    #[Locked]
    public array $sampleRows = [];

    #[Locked]
    public array $fieldOptions = [];

    #[Locked]
    public array $fuzzyMappingSuggestions = [];

    #[Locked]
    public array $profiles = [];

    #[Locked]
    public array $summary = [];

    #[Locked]
    public array $parseMetrics = [];

    public string $gridSearch = '';

    public bool $errorsOnly = false;

    public string $bulkColumn = '';

    public string $bulkFind = '';

    public string $bulkReplacement = '';

    public ?string $completionMessage = null;

    public bool $confirm_apply_catalog = false;

    /** Null until a person has chosen: then drafts are made only when the file is not about products that are there. */
    public ?bool $creates_new = null;

    #[Locked]
    public ?array $applyPlanSnapshot = null;

    #[Locked]
    public array $applyStatus = [];

    public static function canAccess(array $parameters = []): bool
    {
        $user = Auth::user();
        if (! $user instanceof User || ! $user->is_active) {
            return false;
        }

        try {
            $workspace = app(WorkspaceContext::class)->current();

            return app(WorkspaceAuthorization::class)->allows(
                $user,
                $workspace,
                WorkspacePermissions::MANAGE_PRODUCTS,
            );
        } catch (Throwable) {
            return false;
        }
    }

    public function getTitle(): string|Htmlable
    {
        return __('product_import.title');
    }

    public function getSubheading(): ?string
    {
        return __('product_import.subheading');
    }

    public function mount(): void
    {
        $actor = $this->actor();
        $workspace = $this->workspace();
        $this->profiles = app(ProductImportWorkbench::class)->profiles($actor, $workspace);
        $this->fieldOptions = app(ProductImportWorkbench::class)->fieldOptions();

        $this->form->fill([
            'supplier_profile' => null,
            'source_file' => null,
            'sheet' => null,
            'header_row' => 1,
            'encoding' => 'UTF-8',
            'encoding_confirmed' => false,
            'delimiter' => ',',
            'decimal_separator' => null,
            'mapping' => [],
            'unit_conversions' => [],
            'own_articles' => false,
            'save_profile' => false,
            'profile_name' => '',
            'confirm_preview' => false,
        ]);
        $this->refreshApplyState();
    }

    public function form(Schema $schema): Schema
    {
        $workbench = app(ProductImportWorkbench::class);

        return $schema->components([
            Wizard::make([
                Step::make(__('product_import.steps.upload'))
                    ->description(__('product_import.steps.upload_help'))
                    ->schema([
                        Select::make('supplier_profile')
                            ->label(__('product_import.profile'))
                            ->options(collect($this->profiles)->mapWithKeys(fn ($profile, $key) => [$key => $profile['name'] ?? $key])->all())
                            ->placeholder(__('product_import.no_profile'))
                            ->live()
                            ->afterStateUpdated(fn ($state) => $this->applyProfile((string) $state)),
                        FileUpload::make('source_file')
                            ->label(__('product_import.file'))
                            ->acceptedFileTypes([
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'text/csv', 'text/plain', 'application/csv',
                            ])
                            ->maxSize(20480)
                            ->storeFiles(false)
                            ->live()
                            ->afterStateUpdated(fn () => $this->invalidateSource())
                            ->required(),
                        ViewField::make('inspect_source')
                            ->view('filament.product-import.inspect'),
                        Select::make('sheet')
                            ->label(__('product_import.sheet'))
                            ->options(fn (): array => $this->sheetOptions)
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(function ($state): void {
                                $this->guard();
                                $this->invalidateMapping();

                                if (! $this->sourceSessionId || ! is_string($state)) {
                                    return;
                                }

                                $this->data['header_row'] = app(ProductImportWorkbench::class)->suggestHeaderRowForSheet(
                                    $this->actor(),
                                    $this->workspace(),
                                    $this->sourceSessionId,
                                    $state,
                                    (string) ($this->data['encoding'] ?? 'UTF-8'),
                                    (string) ($this->data['delimiter'] ?? ','),
                                );
                            })
                            ->required(),
                        TextInput::make('header_row')
                            ->label(__('product_import.header_row'))
                            ->numeric()->integer()->minValue(1)->maxValue(1000)->required(),
                        Select::make('encoding')
                            ->label(__('product_import.encoding'))
                            ->options(['UTF-8' => 'UTF-8', 'Windows-1251' => 'Windows-1251'])
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (): void {
                                $this->data['encoding_confirmed'] = false;
                                $this->invalidateMapping();
                            }),
                        Checkbox::make('encoding_confirmed')
                            ->label(__('product_import.confirm_encoding'))
                            ->visible(fn (): bool => $this->isCsv)
                            ->required(fn (): bool => $this->isCsv),
                        Select::make('delimiter')
                            ->label(__('product_import.csv_delimiter'))
                            ->options([',' => __('product_import.delimiters.comma'), ';' => __('product_import.delimiters.semicolon'), "\t" => __('product_import.delimiters.tab'), '|' => __('product_import.delimiters.pipe')])
                            ->live()
                            ->afterStateUpdated(fn () => $this->invalidateMapping())
                            ->required(),
                        Select::make('decimal_separator')
                            ->label(__('product_import.decimal_separator'))
                            ->options([',' => __('product_import.decimals.comma'), '.' => __('product_import.decimals.dot')])
                            ->placeholder(__('product_import.choose_decimal_separator'))
                            ->required(),
                    ])->columns(2)
                    ->beforeValidation(fn () => $this->assertSourceInspected())
                    ->afterValidation(fn () => $this->prepareMapping()),
                Step::make(__('product_import.steps.mapping'))
                    ->description(__('product_import.steps.mapping_help'))
                    ->schema(fn (): array => $this->mappingSchema())
                    ->afterValidation(fn () => $this->buildDraft()),
                Step::make(__('product_import.steps.review'))
                    ->description(__('product_import.steps.review_help'))
                    ->schema([
                        ViewField::make('draft_grid')
                            ->view('filament.product-import.grid'),
                    ])
                    ->afterValidation(fn () => $this->refreshApplyPlan()),
                Step::make(__('product_import.steps.finish'))
                    ->description(__('product_import.steps.finish_help'))
                    ->schema([
                        Placeholder::make('summary')
                            ->hiddenLabel()
                            ->content(fn () => new HtmlString(view('filament.product-import.summary', ['summary' => $this->currentSummary()])->render())),
                        Toggle::make('save_profile')
                            ->label(__('product_import.save_profile'))
                            ->live(),
                        TextInput::make('profile_name')
                            ->label(__('product_import.profile_name'))
                            ->visible(fn (Get $get): bool => (bool) $get('save_profile'))
                            ->maxLength(100)
                            ->required(fn (Get $get): bool => (bool) $get('save_profile')),
                        Checkbox::make('confirm_preview')
                            ->label(__('product_import.confirm_no_catalog_write'))
                            ->required(),
                        ViewField::make('apply_catalog')
                            ->view('filament.product-import.apply-catalog'),
                    ]),
            ])
                ->skippable(false)
                ->submitAction(new HtmlString(Blade::render(
                    '<x-filament::button type="submit">'.e(__('product_import.complete_preview')).'</x-filament::button>',
                ))),
        ])->statePath('data');
    }

    private function mappingSchema(): array
    {
        if ($this->headers === []) {
            return [Placeholder::make('mapping_empty')->content(__('product_import.errors.inspect_first'))];
        }

        $components = [
            Placeholder::make('mapping_intro')
                ->hiddenLabel()
                ->content(__('product_import.mapping_intro')),
            Toggle::make('own_articles')
                ->label(__('product_import.own_articles'))
                ->helperText(__('product_import.own_articles_help')),
        ];
        $measures = $this->measures();
        foreach ($this->headers as $index => $header) {
            $samples = collect($this->sampleRows)->map(fn ($row) => $row['values'][$index] ?? null)->filter(fn ($value) => filled($value))->take(3)->implode(' · ');
            $components[] = Select::make('mapping.'.$index)
                ->label($header.($samples !== '' ? ' — '.$samples : ''))
                ->options($this->fieldOptions)
                ->placeholder(__('product_import.skip_column'))
                ->helperText(function (Get $get) use ($index): ?string {
                    $messages = [];
                    if (isset($this->fuzzyMappingSuggestions[$index])) {
                        $messages[] = __('product_import.fuzzy_suggestion', [
                            'field' => $this->fieldOptions[$this->fuzzyMappingSuggestions[$index]] ?? '',
                        ]);
                    }
                    $target = $get('mapping.'.$index);
                    if (is_string($target) && $target !== '' && $target !== ProductImportWorkbench::PRICE_TARGET_ID) {
                        $binding = FieldBinding::query()
                            ->with('fieldDefinition')
                            ->find($target);
                        if ($binding?->fieldDefinition?->is_localizable === true) {
                            $messages[] = __('product_import.mapping.localizable_not_imported');
                        }
                    }

                    return $messages === [] ? null : implode(' ', $messages);
                })
                ->searchable()
                ->live();
            $components[] = Select::make('unit_conversions.'.$index)
                ->label(__('product_import.unit_rule'))
                ->visible(fn (Get $get): bool => isset($measures[$get('mapping.'.$index)]))
                ->options(function (Get $get) use ($measures, $index): array {
                    $unit = $measures[$get('mapping.'.$index)] ?? null;

                    return $unit === null ? [] : MeasureUnits::options(app()->getLocale(), [$unit, ...MeasureUnits::comparable($unit)]);
                })
                ->placeholder(function (Get $get) use ($measures, $header, $index): string {
                    $unit = $measures[$get('mapping.'.$index)] ?? null;
                    $stated = $unit === null ? null : MeasureUnits::ofHeading((string) $header, $unit)[1];

                    return is_string($stated) ? __('product_import.unit_from_heading', ['unit' => MeasureUnits::symbol($stated, app()->getLocale())]) : __('product_import.unit_from_cells');
                });
        }

        return $components;
    }

    /** @return array<string, string> binding => unit of its field, for fields that are measured */
    private function measures(): array
    {
        return FieldBinding::query()->whereIn('id', array_filter(array_keys($this->fieldOptions), Str::isUuid(...)))->with('fieldDefinition')->get()
            ->mapWithKeys(static fn (FieldBinding $binding): array => [(string) $binding->getKey() => $binding->fieldDefinition?->measureUnit()])
            ->filter()->all();
    }

    public function inspectSource(): void
    {
        $this->guard();
        $this->invalidateSource();

        try {
            $file = $this->uploadedSourceFile();
            if (! $file) {
                throw new \RuntimeException(__('product_import.errors.choose_file'));
            }

            $path = $file->getRealPath();
            $name = $file->getClientOriginalName();
            $extension = strtolower($file->getClientOriginalExtension());
            $uploadSha256 = is_string($path) ? hash_file('sha256', $path) : false;
            if (! is_string($path) || ! is_string($uploadSha256)) {
                throw new \RuntimeException(__('product_import.errors.read_file'));
            }

            $result = app(ProductImportWorkbench::class)->begin($this->actor(), $this->workspace(), $path, $extension, $name);
            $this->sourceSessionId = $result['id'];
            $this->sourceUploadSha256 = $uploadSha256;
            $this->isCsv = $extension === 'csv';
            $this->sourceFileName = $result['file_name'];
            $this->sheetOptions = array_combine($result['sheets'], $result['sheets']) ?: [];

            $profile = $this->profiles[$this->data['supplier_profile'] ?? ''] ?? [];
            $profileSelected = isset($this->profiles[$this->data['supplier_profile'] ?? '']);
            $profileSheet = (string) ($profile['sheet'] ?? '');
            $selectedSheet = $profileSelected && in_array($profileSheet, $result['sheets'], true)
                ? $profileSheet
                : ($result['sheets'][0] ?? null);

            $this->data['sheet'] = $this->isCsv ? 'CSV' : $selectedSheet;
            $this->data['header_row'] = (string) ($profileSelected
                ? max(1, (int) ($profile['header_row'] ?? $result['suggested_header_row']))
                : $result['suggested_header_row']);
            $this->data['encoding'] = $profileSelected
                ? (string) ($profile['encoding'] ?? $result['suggested_encoding'])
                : $result['suggested_encoding'];
            $this->data['delimiter'] = $profileSelected
                ? (string) ($profile['delimiter'] ?? $result['suggested_delimiter'] ?? ',')
                : ($result['suggested_delimiter'] ?? ',');
            $this->data['decimal_separator'] = $profileSelected
                ? ($profile['decimal_separator'] ?? '.')
                : ($this->isCsv ? null : '.');
            $this->data['encoding_confirmed'] = ! $this->isCsv || ($this->data['encoding'] ?? 'UTF-8') === 'UTF-8';

            Notification::make()->title(__('product_import.file_checked'))->success()->send();
        } catch (Throwable $exception) {
            $this->invalidateSource();
            Notification::make()->title(__('product_import.error_title'))->body($exception->getMessage())->danger()->send();
        }
    }

    private function applyProfile(string $key): void
    {
        $this->guard();
        if (! isset($this->profiles[$key])) {
            return;
        }

        $profile = $this->profiles[$key];
        foreach (['sheet', 'header_row', 'encoding', 'delimiter', 'decimal_separator'] as $field) {
            if (array_key_exists($field, $profile)) {
                $this->data[$field] = $profile[$field];
            }
        }
        $this->data['mapping'] = [];
        $this->data['unit_conversions'] = [];
        $this->invalidateMapping();
        $this->data['own_articles'] = (bool) ($profile['own_articles'] ?? false);
        $this->data['encoding_confirmed'] = ($profile['encoding'] ?? 'UTF-8') === 'UTF-8';
    }

    private function uploadedSourceFile(): ?TemporaryUploadedFile
    {
        $file = $this->data['source_file'] ?? null;
        if (is_array($file)) {
            $file = reset($file);
        }

        return $file instanceof TemporaryUploadedFile ? $file : null;
    }

    private function invalidateSource(): void
    {
        $this->sourceSessionId = null;
        $this->sourceUploadSha256 = null;
        $this->sourceFileName = '';
        $this->isCsv = false;
        $this->sheetOptions = [];
        $this->invalidateMapping();
        $this->data['sheet'] = null;
        $this->data['header_row'] = 1;
    }

    private function invalidateMapping(): void
    {
        $this->mappingStructureSignature = null;
        $this->mappingContextFingerprint = null;
        $this->headers = [];
        $this->sampleRows = [];
        $this->fuzzyMappingSuggestions = [];
        $this->summary = [];
        $this->parseMetrics = [];
        $this->completionMessage = null;
        $this->applyPlanSnapshot = null;
        $this->applyStatus = [];
        $this->confirm_apply_catalog = false;
        $this->creates_new = null;
        $this->data['mapping'] = [];
        $this->data['unit_conversions'] = [];
    }

    private function assertSourceInspected(): void
    {
        $file = $this->uploadedSourceFile();
        $path = $file?->getRealPath();
        $currentUploadSha256 = is_string($path) ? hash_file('sha256', $path) : false;

        if (
            ! $this->sourceSessionId
            || ! is_string($currentUploadSha256)
            || ! is_string($this->sourceUploadSha256)
            || ! hash_equals($this->sourceUploadSha256, $currentUploadSha256)
        ) {
            throw ValidationException::withMessages(['data.source_file' => __('product_import.errors.inspect_first')]);
        }
        if ($this->isCsv && ! ($this->data['encoding_confirmed'] ?? false)) {
            throw ValidationException::withMessages(['data.encoding_confirmed' => __('product_import.errors.confirm_encoding')]);
        }
    }

    private function prepareMapping(): void
    {
        $this->guard();
        $this->assertSourceInspected();

        $sheet = (string) ($this->data['sheet'] ?? 'CSV');
        $headerRow = max(1, (int) ($this->data['header_row'] ?? 1));
        $encoding = (string) ($this->data['encoding'] ?? 'UTF-8');
        $delimiter = (string) ($this->data['delimiter'] ?? ',');
        $workbench = app(ProductImportWorkbench::class);
        $preview = $workbench->preview(
            $this->actor(), $this->workspace(), (string) $this->sourceSessionId,
            $sheet, $headerRow, $encoding, $delimiter,
        );
        $this->headers = $preview['headers'];
        $this->sampleRows = $preview['sample'];

        $structureSignature = $workbench->mappingStructureSignature($sheet, $headerRow, $encoding, $delimiter, $this->headers);
        $contextFingerprint = hash('sha256', $this->sourceSessionId."\0".$structureSignature);
        $preserveConfirmedMapping = is_string($this->mappingContextFingerprint)
            && hash_equals($this->mappingContextFingerprint, $contextFingerprint);

        $profile = $this->profiles[$this->data['supplier_profile'] ?? ''] ?? [];
        $profileSelected = isset($this->profiles[$this->data['supplier_profile'] ?? '']);
        $profileMatchesStructure = $profileSelected
            && $workbench->profileMatchesStructure($profile, $structureSignature);

        if ($preserveConfirmedMapping) {
            $mapping = $this->data['mapping'] ?? [];
            $unitConversions = $this->data['unit_conversions'] ?? [];
        } elseif ($profileMatchesStructure) {
            $profileMapping = is_array($profile['mapping'] ?? null) ? $profile['mapping'] : [];
            $profileUnits = is_array($profile['unit_conversions'] ?? null) ? $profile['unit_conversions'] : [];
            $mapping = array_intersect_key($profileMapping, array_fill_keys(array_keys($this->headers), true));
            $unitConversions = array_intersect_key($profileUnits, array_fill_keys(array_keys($this->headers), true));
        } else {
            $mapping = $workbench->suggestMappings($this->headers);
            $unitConversions = [];

            if ($profileSelected) {
                Notification::make()
                    ->title(__('product_import.profile_structure_mismatch'))
                    ->warning()
                    ->send();
            }
        }

        $this->data['mapping'] = $mapping;
        $this->data['unit_conversions'] = array_map(ProductImportFieldCoercion::sourceUnit(...), $unitConversions);
        $this->data['own_articles'] = ($this->data['own_articles'] ?? false) || $workbench->hasOwnArticles($this->headers);
        $this->fuzzyMappingSuggestions = $workbench->suggestFuzzyMappings($this->headers, $mapping);
        $this->mappingStructureSignature = $structureSignature;
        $this->mappingContextFingerprint = $contextFingerprint;
    }

    private function buildDraft(): void
    {
        $this->guard();
        $this->assertSourceInspected();

        $sheet = (string) ($this->data['sheet'] ?? 'CSV');
        $headerRow = max(1, (int) ($this->data['header_row'] ?? 1));
        $encoding = (string) ($this->data['encoding'] ?? 'UTF-8');
        $delimiter = (string) ($this->data['delimiter'] ?? ',');
        $workbench = app(ProductImportWorkbench::class);
        $preview = $workbench->preview(
            $this->actor(), $this->workspace(), (string) $this->sourceSessionId,
            $sheet, $headerRow, $encoding, $delimiter,
        );
        $freshStructureSignature = $workbench->mappingStructureSignature(
            $sheet,
            $headerRow,
            $encoding,
            $delimiter,
            $preview['headers'],
        );
        $freshContextFingerprint = hash('sha256', $this->sourceSessionId."\0".$freshStructureSignature);

        if (
            ! is_string($this->mappingStructureSignature)
            || ! hash_equals($this->mappingStructureSignature, $freshStructureSignature)
            || ! is_string($this->mappingContextFingerprint)
            || ! hash_equals($this->mappingContextFingerprint, $freshContextFingerprint)
            || $this->headers !== $preview['headers']
        ) {
            $this->data['mapping'] = [];
            $this->data['unit_conversions'] = [];
            $this->mappingStructureSignature = null;
            $this->mappingContextFingerprint = null;

            throw ValidationException::withMessages(['data.mapping' => __('product_import.errors.source_changed')]);
        }

        $this->headers = $preview['headers'];
        $this->sampleRows = $preview['sample'];

        $columnsByBinding = [];
        foreach (($this->data['mapping'] ?? []) as $column => $id) {
            if ($id === null || $id === '') {
                continue;
            }
            if (! is_string($id) || ! ctype_digit((string) $column) || ! array_key_exists((int) $column, $this->headers)) {
                throw ValidationException::withMessages(['data.mapping' => __('product_import.errors.mapping_target')]);
            }
            $columnsByBinding[$id][] = (string) $column;
        }
        $errors = [];
        foreach ($columnsByBinding as $columns) {
            if (count($columns) > 1) {
                foreach ($columns as $column) {
                    $errors['data.mapping.'.$column] = __('product_import.errors.mapping_conflict');
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $ids = collect(array_keys($columnsByBinding))->values();
        $bindingIds = $ids->reject(fn ($id): bool => (string) $id === ProductImportWorkbench::PRICE_TARGET_ID)->values();
        $bindings = FieldBinding::query()
            ->whereIn('object_type', ['product', 'product_variant'])
            ->where('status', 'active')
            ->with('fieldDefinition')
            ->whereHas('fieldDefinition', fn ($query) => $query
                ->where('code', '!=', 'internal_product_id')
                ->where('status', 'active'))
            ->whereIn('id', $bindingIds)
            ->get()
            ->keyBy(fn ($binding) => (string) $binding->getKey());
        if ($bindings->count() !== $bindingIds->count()) {
            throw ValidationException::withMessages(['data.mapping' => __('product_import.errors.mapping_target')]);
        }
        $mapping = [];
        foreach (($this->data['mapping'] ?? []) as $column => $id) {
            if ((string) $id === ProductImportWorkbench::PRICE_TARGET_ID) {
                $mapping[(int) $column] = [
                    'binding_id' => null,
                    'code' => 'price',
                    'label' => __('product_import.price_target'),
                    'data_type' => 'decimal',
                    'object_type' => 'product_variant',
                    'required' => true,
                    'unit' => 'none',
                ];

                continue;
            }

            $binding = $bindings->get((string) $id);
            if (! $binding || ! $binding->fieldDefinition) {
                continue;
            }
            $field = $binding->fieldDefinition;
            $mapping[(int) $column] = [
                'binding_id' => (string) $binding->getKey(),
                'code' => (string) $field->code,
                'label' => $field->localizedLabel(app()->getLocale()),
                'data_type' => $field->data_type?->value ?? (string) $field->data_type,
                'object_type' => $binding->object_type?->value ?? (string) $binding->object_type,
                'required' => (bool) $binding->is_required,
                'unit' => $this->data['unit_conversions'][$column] ?? 'none',
                'measure' => $field->measureUnit(),
                ...($field->code === 'sku' ? ['is_ours' => (bool) ($this->data['own_articles'] ?? false)] : []),
            ];
        }

        $unitValidationErrors = [];
        foreach (ProductImportFieldCoercion::mappingUnitErrors($mapping) as $column => $code) {
            $unit = (string) ($mapping[$column]['unit'] ?? 'none');
            [, $resultUnit] = ProductImportFieldCoercion::conversion($unit);
            $storageUnit = ProductImportFieldCoercion::storageUnitForCode($code) ?? '';
            $unitValidationErrors['data.unit_conversions.'.$column] = __('product_import.validation.unit_mismatch', [
                'field' => (string) ($mapping[$column]['label'] ?? $code),
                'result_unit' => $this->storageUnitLabel($resultUnit),
                'storage_unit' => $this->storageUnitLabel($storageUnit),
            ]);
        }
        if ($unitValidationErrors !== []) {
            throw ValidationException::withMessages($unitValidationErrors);
        }

        $this->parseMetrics = app(ProductImportWorkbench::class)->buildDraft(
            $this->actor(), $this->workspace(), $this->sourceSessionId,
            (string) ($this->data['sheet'] ?? 'CSV'), max(1, (int) ($this->data['header_row'] ?? 1)),
            (string) ($this->data['encoding'] ?? 'UTF-8'), (string) ($this->data['delimiter'] ?? ','),
            (string) ($this->data['decimal_separator'] ?? '.'), $mapping,
            $this->mappingStructureSignature,
        );
        $unitless = app(ProductImportWorkbench::class)->sessionInfo($this->actor(), $this->workspace(), (string) $this->sourceSessionId)['unitless'] ?? [];
        if ($unitless !== []) {
            throw ValidationException::withMessages(array_combine(
                array_map(static fn (int|string $column): string => 'data.unit_conversions.'.$column, array_keys($unitless)),
                array_map(static fn (string $field): string => __('product_import.errors.unit_needed', ['field' => $field]), array_values($unitless)),
            ));
        }
        $this->dispatch('product-import-grid-refresh');
        $this->refreshApplyPlan();
    }

    public function gridColumns(): array
    {
        $this->guard();
        $columns = [];
        foreach ($this->headers as $index => $header) {
            $bindingId = $this->data['mapping'][$index] ?? null;
            $target = $this->fieldOptions[$bindingId] ?? null;
            $columns[] = [
                'title' => $target ? $header.' → '.$target : $header,
                'field' => 'col_'.$index,
                'editor' => true,
                'headerFilter' => 'input',
                'headerFilterFunc' => 'like',
                'minWidth' => 145,
                'widthGrow' => 1,
            ];
        }

        return $columns;
    }

    public function updatedGridSearch(): void
    {
        $this->guard();
        $this->gridSearch = mb_substr($this->gridSearch, 0, 200);
        $this->dispatch('product-import-grid-refresh');
    }

    public function gridData(array $params = []): array
    {
        $this->guard();

        return app(ProductImportWorkbench::class)->grid(
            $this->actor(), $this->workspace(), (string) $this->sourceSessionId,
            $params, $this->gridSearch, $this->errorsOnly,
        );
    }

    public function updateDraftCell(string $rowKey, string $field, mixed $value): array
    {
        $this->guard();
        $this->applyPlanSnapshot = null;

        return app(ProductImportWorkbench::class)->updateCell($this->actor(), $this->workspace(), (string) $this->sourceSessionId, $rowKey, $field, $value);
    }

    public function setGridSearch(string $value): void
    {
        $this->guard();
        $this->gridSearch = mb_substr($value, 0, 200);
        $this->dispatch('product-import-grid-refresh');
    }

    public function toggleErrorsOnly(): void
    {
        $this->guard();
        $this->errorsOnly = ! $this->errorsOnly;
        $this->dispatch('product-import-grid-refresh');
    }

    public function bulkReplace(): void
    {
        $this->guard();
        try {
            $count = app(ProductImportWorkbench::class)->bulkReplace(
                $this->actor(), $this->workspace(), (string) $this->sourceSessionId,
                $this->bulkColumn, $this->bulkFind, $this->bulkReplacement,
            );
            $this->applyPlanSnapshot = null;
            Notification::make()->title(__('product_import.bulk_updated', ['count' => $count]))->success()->send();
            $this->dispatch('product-import-grid-refresh');
        } catch (Throwable $exception) {
            Notification::make()->title(__('product_import.error_title'))->body($exception->getMessage())->danger()->send();
        }
    }

    public function downloadReport(): StreamedResponse
    {
        $this->guard();
        $csv = app(ProductImportWorkbench::class)->reportCsv($this->actor(), $this->workspace(), (string) $this->sourceSessionId);

        return response()->streamDownload(static function () use ($csv): void {
            echo "\xEF\xBB\xBF".$csv;
        }, 'babypark-product-import-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function currentSummary(): array
    {
        $this->guard();
        if (! $this->sourceSessionId) {
            return [];
        }
        try {
            $this->summary = app(ProductImportWorkbench::class)->summary($this->actor(), $this->workspace(), $this->sourceSessionId);
        } catch (Throwable) {
            $this->summary = [];
        }

        return $this->summary;
    }

    public function finishPreview(): void
    {
        $this->guard();
        $this->assertSourceInspected();

        if (! ($this->data['confirm_preview'] ?? false)) {
            throw ValidationException::withMessages(['data.confirm_preview' => __('product_import.errors.confirm_preview')]);
        }

        $workbench = app(ProductImportWorkbench::class);
        $meta = $workbench->sessionInfo($this->actor(), $this->workspace(), (string) $this->sourceSessionId);
        if (! ($meta['draft_ready'] ?? false) || ! is_array($meta['headers'] ?? null)) {
            throw ValidationException::withMessages(['data.confirm_preview' => __('product_import.errors.draft_missing')]);
        }

        $structureSignature = $workbench->mappingStructureSignature(
            (string) ($this->data['sheet'] ?? 'CSV'),
            max(1, (int) ($this->data['header_row'] ?? 1)),
            (string) ($this->data['encoding'] ?? 'UTF-8'),
            (string) ($this->data['delimiter'] ?? ','),
            $meta['headers'],
        );
        $contextFingerprint = hash('sha256', $this->sourceSessionId."\0".$structureSignature);

        if (
            ! is_string($meta['mapping_structure_signature'] ?? null)
            || ! hash_equals($meta['mapping_structure_signature'], $structureSignature)
            || ! is_string($this->mappingStructureSignature)
            || ! hash_equals($this->mappingStructureSignature, $structureSignature)
            || ! is_string($this->mappingContextFingerprint)
            || ! hash_equals($this->mappingContextFingerprint, $contextFingerprint)
        ) {
            throw ValidationException::withMessages(['data.confirm_preview' => __('product_import.errors.source_changed')]);
        }

        if (($this->data['save_profile'] ?? false) === true) {
            $profileMapping = [];
            foreach ($meta['mapping'] ?? [] as $column => $definition) {
                $target = ($definition['code'] ?? null) === 'price'
                    ? ProductImportWorkbench::PRICE_TARGET_ID
                    : ($definition['binding_id'] ?? null);

                if (is_string($target) && $target !== '') {
                    $profileMapping[$column] = $target;
                }
            }

            $submittedUnitConversions = is_array($this->data['unit_conversions'] ?? null)
                ? $this->data['unit_conversions']
                : [];
            $unitConversions = [];
            foreach ($meta['headers'] as $column => $_header) {
                $unit = ProductImportFieldCoercion::sourceUnit($submittedUnitConversions[$column] ?? null);
                if ($unit !== null) {
                    $unitConversions[$column] = $unit;
                }
            }

            $workbench->saveProfile(
                $this->actor(), $this->workspace(), (string) ($this->data['profile_name'] ?? ''),
                [
                    'sheet' => $meta['sheet'] ?? null,
                    'header_row' => $meta['header_row'] ?? 1,
                    'encoding' => $meta['encoding'] ?? 'UTF-8',
                    'delimiter' => $meta['delimiter'] ?? ',',
                    'decimal_separator' => $meta['decimal_separator'] ?? '.',
                    'mapping_structure_signature' => $meta['mapping_structure_signature'],
                    'mapping' => $profileMapping,
                    'unit_conversions' => $unitConversions,
                    'own_articles' => (bool) ($this->data['own_articles'] ?? false),
                ],
            );
        }

        $summary = $this->currentSummary();
        $this->completionMessage = __('product_import.completed', ['ready' => $summary['ready'] ?? 0, 'errors' => $summary['errors'] ?? 0]);
        Notification::make()->title(__('product_import.preview_done'))->body($this->completionMessage)->success()->send();
    }

    public function refreshApplyPlan(): void
    {
        $this->guard();
        if (! $this->sourceSessionId) {
            $this->applyPlanSnapshot = null;

            return;
        }

        try {
            $plan = app(ProductImportApplier::class)->plan($this->actor(), $this->workspace(), (string) $this->sourceSessionId);
            $this->applyPlanSnapshot = $this->planToArray($plan);
            $this->creates_new ??= $plan->createsByDefault();
        } catch (Throwable) {
            $this->applyPlanSnapshot = null;
        }
    }

    public function refreshApplyState(): void
    {
        $this->guard();
        if (! $this->sourceSessionId) {
            $this->applyStatus = [];

            return;
        }

        try {
            $this->applyStatus = app(ProductImportApplier::class)->applyStatus(
                $this->actor(),
                $this->workspace(),
                (string) $this->sourceSessionId,
            );
        } catch (Throwable) {
            $this->applyStatus = [];
        }
    }

    public function startApplyCatalog(): void
    {
        $this->guard();

        if (! $this->confirm_apply_catalog) {
            throw ValidationException::withMessages([
                'confirm_apply_catalog' => __('product_import.apply.errors.confirm'),
            ]);
        }

        $shown = $this->applyPlanSnapshot['stamp'] ?? null;
        $this->refreshApplyPlan();
        $plan = $this->applyPlanSnapshot ?? [];
        if ($shown !== null && $shown !== ($plan['stamp'] ?? null)) {
            $this->confirm_apply_catalog = false;

            throw ValidationException::withMessages(['confirm_apply_catalog' => __('product_import.apply.errors.changed')]);
        }
        if (! $this->hasSomethingToApply()) {
            throw ValidationException::withMessages([
                'confirm_apply_catalog' => __('product_import.apply.errors.nothing_to_create'),
            ]);
        }

        if (in_array((string) ($this->applyStatus['status'] ?? 'none'), ['running', 'done'], true)) {
            throw ValidationException::withMessages([
                'confirm_apply_catalog' => __('product_import.apply.errors.locked'),
            ]);
        }

        try {
            app(ProductImportApplier::class)->dispatchApply(
                $this->actor(),
                $this->workspace(),
                (string) $this->sourceSessionId,
                (string) $this->mappingStructureSignature,
                (string) $this->mappingContextFingerprint,
                $this->creates_new,
            );
        } catch (Throwable $exception) {
            Notification::make()
                ->title(__('product_import.error_title'))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->refreshApplyState();
        Notification::make()
            ->title(__('product_import.apply.started'))
            ->success()
            ->send();
    }

    public function downloadApplyReport(): StreamedResponse
    {
        $this->guard();
        $csv = app(ProductImportApplier::class)->applyReportCsv(
            $this->actor(),
            $this->workspace(),
            (string) $this->sourceSessionId,
        );

        return response()->streamDownload(static function () use ($csv): void {
            echo "\xEF\xBB\xBF".$csv;
        }, 'babypark-product-import-apply-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function applyCatalogProductListUrl(): string
    {
        return ProductResource::getUrl('index', [
            'sort' => 'updated_at:desc',
        ]);
    }

    public function canStartApplyCatalog(): bool
    {
        if (! $this->confirm_apply_catalog) {
            return false;
        }

        if (! $this->hasSomethingToApply()) {
            return false;
        }

        $status = (string) ($this->applyStatus['status'] ?? 'none');

        return ! in_array($status, ['running', 'done'], true);
    }

    private function hasSomethingToApply(): bool
    {
        $plan = $this->applyPlanSnapshot ?? [];

        return ($this->creates_new ? (int) ($plan['will_create'] ?? 0) : 0) + (int) ($plan['will_fill'] ?? 0) + (int) ($plan['questions'] ?? 0) > 0;
    }

    public function applyIsRunning(): bool
    {
        return ($this->applyStatus['status'] ?? null) === 'running';
    }

    public function applyIsDone(): bool
    {
        return ($this->applyStatus['status'] ?? null) === 'done';
    }

    private function storageUnitLabel(string $unit): string
    {
        if ($unit === '') {
            return '';
        }

        $key = 'product_import.storage_unit_labels.'.$unit;
        $label = __($key);

        return $label !== $key ? $label : $unit;
    }

    /** @return array<string, mixed> */
    private function planToArray(ProductImportApplyPlan $plan): array
    {
        return [
            'will_create' => $plan->willCreate,
            'will_fill' => $plan->willFill,
            'skip_uncertain' => $plan->skipUncertain,
            'held_values' => $plan->heldValues,
            'questions' => $plan->questions,
            'foreign' => $plan->foreign,
            'stamp' => $plan->stamp(),
            'skip_errors' => $plan->skipErrors,
            'skip_no_sku' => $plan->skipNoSku,
            'skip_sku_exists' => $plan->skipSkuExists,
            'skip_file_duplicate' => $plan->skipFileDuplicate,
            'brand_unresolved' => $plan->brandUnresolved,
            'category_unresolved' => $plan->categoryUnresolved,
            'not_applied_field_codes' => $plan->notAppliedFieldCodes,
        ];
    }

    public function downloadDemo(): BinaryFileResponse
    {
        $this->guard();
        $path = tempnam(sys_get_temp_dir(), 'babypark-import-demo-');
        if (! is_string($path)) {
            abort(500);
        }
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Інструкція');
        $writer->addRow(Row::fromValues(['Демо імпорту BabyPark']));
        $writer->addRow(Row::fromValues(['Практичний аркуш починається з третього рядка.']));
        $writer->addNewSheetAndMakeItCurrent();
        $writer->getCurrentSheet()->setName('Прайс постачальника');
        $writer->addRow(Row::fromValues(['Прайс від 28.11.2026']));
        $writer->addRow(Row::fromValues(['Тестовий файл для закритого preview']));
        $writer->addRow(Row::fromValues(['Артикул', 'Назва', 'Ціна', 'GTIN', 'Вага, г']));
        $writer->addRow(Row::fromValues(['0000123', 'Коляска Demo One', '12 345,50', '04812345678901', '8500']));
        $writer->addRow(Row::fromValues(['0000124', '', '12,3.4', '00123456789012', '']));
        $writer->addRow(Row::fromValues(['SKU-03', 'Автокрісло Demo', '4599,99', '04812345678918', '6200']));
        $writer->close();

        return response()->download($path, 'babypark-import-demo.xlsx')->deleteFileAfterSend(true);
    }

    private function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && static::canAccess(), 403);

        return $user;
    }

    private function workspace(): Workspace
    {
        return app(WorkspaceContext::class)->current();
    }

    private function guard(): void
    {
        $this->actor();
        $this->workspace();
    }
}
