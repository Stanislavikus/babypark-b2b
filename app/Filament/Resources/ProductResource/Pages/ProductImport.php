<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Models\FieldBinding;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ProductImport\ProductImportWorkbench;
use App\Services\Workspace\WorkspaceAuthorization;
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
use Illuminate\Validation\ValidationException;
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

    public ?string $sourceSessionId = null;

    public string $sourceFileName = '';

    public bool $isCsv = false;

    public array $sheetOptions = [];

    public array $headers = [];

    public array $sampleRows = [];

    public array $fieldOptions = [];

    public array $fuzzyMappingSuggestions = [];

    public array $profiles = [];

    public array $summary = [];

    public array $parseMetrics = [];

    public string $gridSearch = '';

    public bool $errorsOnly = false;

    public string $bulkColumn = '';

    public string $bulkFind = '';

    public string $bulkReplacement = '';

    public ?string $completionMessage = null;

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
            'save_profile' => false,
            'profile_name' => '',
            'confirm_preview' => false,
        ]);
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
                            ->required(),
                        ViewField::make('inspect_source')
                            ->view('filament.product-import.inspect'),
                        Select::make('sheet')
                            ->label(__('product_import.sheet'))
                            ->options(fn (): array => $this->sheetOptions)
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(function ($state): void {
                                if (! $this->sourceSessionId || ! is_string($state)) {
                                    return;
                                }

                                $this->guard();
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
                            ->afterStateUpdated(fn () => $this->data['encoding_confirmed'] = false),
                        Checkbox::make('encoding_confirmed')
                            ->label(__('product_import.confirm_encoding'))
                            ->visible(fn (): bool => $this->isCsv)
                            ->required(fn (): bool => $this->isCsv),
                        Select::make('delimiter')
                            ->label(__('product_import.csv_delimiter'))
                            ->options([',' => __('product_import.delimiters.comma'), ';' => __('product_import.delimiters.semicolon'), "\t" => __('product_import.delimiters.tab'), '|' => __('product_import.delimiters.pipe')])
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
                    ]),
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
        ];
        foreach ($this->headers as $index => $header) {
            $samples = collect($this->sampleRows)->map(fn ($row) => $row['values'][$index] ?? null)->filter(fn ($value) => filled($value))->take(3)->implode(' · ');
            $components[] = Select::make('mapping.'.$index)
                ->label($header.($samples !== '' ? ' — '.$samples : ''))
                ->options($this->fieldOptions)
                ->placeholder(__('product_import.skip_column'))
                ->helperText(isset($this->fuzzyMappingSuggestions[$index])
                    ? __('product_import.fuzzy_suggestion', ['field' => $this->fieldOptions[$this->fuzzyMappingSuggestions[$index]] ?? ''])
                    : null)
                ->searchable()
                ->live();
            $components[] = Select::make('unit_conversions.'.$index)
                ->label(__('product_import.unit_rule'))
                ->options([
                    'none' => __('product_import.units.none'),
                    'g_to_kg' => __('product_import.units.g_to_kg'),
                    'mm_to_cm' => __('product_import.units.mm_to_cm'),
                    'cm_to_m' => __('product_import.units.cm_to_m'),
                    'cm3_to_m3' => __('product_import.units.cm3_to_m3'),
                ])
                ->default('none');
        }

        return $components;
    }

    public function inspectSource(): void
    {
        $this->guard();
        try {
            $file = $this->data['source_file'] ?? null;
            if (is_array($file)) {
                $file = reset($file);
            }
            if (! $file) {
                throw new \RuntimeException(__('product_import.errors.choose_file'));
            }

            if (! ($file instanceof TemporaryUploadedFile)) {
                throw new \RuntimeException(__('product_import.errors.choose_file'));
            }
            $path = $file->getRealPath();
            $name = $file->getClientOriginalName();
            $extension = strtolower($file->getClientOriginalExtension());

            $result = app(ProductImportWorkbench::class)->begin($this->actor(), $this->workspace(), $path, $extension, $name);
            $this->sourceSessionId = $result['id'];
            $this->isCsv = $extension === 'csv';
            $this->sourceFileName = $result['file_name'];
            $this->sheetOptions = array_combine($result['sheets'], $result['sheets']) ?: [];
            $this->data['sheet'] = $this->data['sheet'] ?: ($result['sheets'][0] ?? null);
            $profileSelected = isset($this->profiles[$this->data['supplier_profile'] ?? '']);
            if (! $profileSelected) {
                $this->data['header_row'] = (string) $result['suggested_header_row'];
                $this->data['encoding'] = $result['suggested_encoding'];
                $this->data['delimiter'] = $result['suggested_delimiter'] ?? null;
                $this->data['decimal_separator'] = $this->isCsv ? null : '.';
                $this->data['encoding_confirmed'] = ! $this->isCsv;
            }
            if ($extension === 'csv') {
                $this->data['sheet'] = 'CSV';
            }
            Notification::make()->title(__('product_import.file_checked'))->success()->send();
        } catch (Throwable $exception) {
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
        foreach (['sheet', 'header_row', 'encoding', 'delimiter', 'decimal_separator', 'mapping', 'unit_conversions'] as $field) {
            if (array_key_exists($field, $profile)) {
                $this->data[$field] = $profile[$field];
            }
        }
        $this->data['encoding_confirmed'] = ($profile['encoding'] ?? 'UTF-8') === 'UTF-8';
    }

    private function assertSourceInspected(): void
    {
        if (! $this->sourceSessionId) {
            throw ValidationException::withMessages(['data.source_file' => __('product_import.errors.inspect_first')]);
        }
        if ($this->isCsv && ! ($this->data['encoding_confirmed'] ?? false)) {
            throw ValidationException::withMessages(['data.encoding_confirmed' => __('product_import.errors.confirm_encoding')]);
        }
    }

    private function prepareMapping(): void
    {
        $this->guard();
        $headerRow = max(1, (int) ($this->data['header_row'] ?? 1));
        $preview = app(ProductImportWorkbench::class)->preview(
            $this->actor(), $this->workspace(), $this->sourceSessionId,
            (string) ($this->data['sheet'] ?? 'CSV'), $headerRow,
            (string) ($this->data['encoding'] ?? 'UTF-8'), (string) ($this->data['delimiter'] ?? ','),
        );
        $this->headers = $preview['headers'];
        $this->sampleRows = $preview['sample'];
        $profile = $this->profiles[$this->data['supplier_profile'] ?? ''] ?? [];
        $workbench = app(ProductImportWorkbench::class);
        $automaticMappings = $workbench->suggestMappings($this->headers, $profile['mapping'] ?? []);
        $this->data['mapping'] = $this->data['mapping'] ?: $automaticMappings;
        $this->fuzzyMappingSuggestions = $workbench->suggestFuzzyMappings($this->headers, $this->data['mapping'] ?? []);
        $this->data['unit_conversions'] = $this->data['unit_conversions'] ?: ($profile['unit_conversions'] ?? []);
    }

    private function buildDraft(): void
    {
        $this->guard();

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
            ];
        }
        $this->parseMetrics = app(ProductImportWorkbench::class)->buildDraft(
            $this->actor(), $this->workspace(), $this->sourceSessionId,
            (string) ($this->data['sheet'] ?? 'CSV'), max(1, (int) ($this->data['header_row'] ?? 1)),
            (string) ($this->data['encoding'] ?? 'UTF-8'), (string) ($this->data['delimiter'] ?? ','),
            (string) ($this->data['decimal_separator'] ?? '.'), $mapping,
        );
        $this->dispatch('product-import-grid-refresh');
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
        if (! ($this->data['confirm_preview'] ?? false)) {
            throw ValidationException::withMessages(['data.confirm_preview' => __('product_import.errors.confirm_preview')]);
        }
        if (($this->data['save_profile'] ?? false) === true) {
            app(ProductImportWorkbench::class)->saveProfile(
                $this->actor(), $this->workspace(), (string) ($this->data['profile_name'] ?? ''),
                [
                    'sheet' => $this->data['sheet'] ?? null,
                    'header_row' => $this->data['header_row'] ?? 1,
                    'encoding' => $this->data['encoding'] ?? 'UTF-8',
                    'delimiter' => $this->data['delimiter'] ?? ',',
                    'decimal_separator' => $this->data['decimal_separator'] ?? '.',
                    'mapping' => $this->data['mapping'] ?? [],
                    'unit_conversions' => $this->data['unit_conversions'] ?? [],
                ],
            );
        }
        $summary = $this->currentSummary();
        $this->completionMessage = __('product_import.completed', ['ready' => $summary['ready'] ?? 0, 'errors' => $summary['errors'] ?? 0]);
        Notification::make()->title(__('product_import.preview_done'))->body($this->completionMessage)->success()->send();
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
