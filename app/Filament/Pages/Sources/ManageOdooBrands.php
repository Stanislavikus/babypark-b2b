<?php

namespace App\Filament\Pages\Sources;

use App\Enums\ProductLifecycleStatus;
use App\Filament\Resources\ProductResource;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\BrandManager;
use App\Services\Sources\Odoo\OdooBrandMappingService;
use App\Services\Sources\Odoo\OdooDataSourceLocator;
use App\Support\Connectors\ConnectorAuthorization;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * @property-read Schema $form
 */
class ManageOdooBrands extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    protected static ?string $slug = 'data-sources/odoo/brands';

    protected string $view = 'filament.pages.sources.manage-odoo-brands';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var list<array{external_id: string, name: string, products: int, brand_id: ?string, suggested_brand_id: ?string, not_brand: bool}>|null */
    private ?array $rows = null;

    /** @var array<string, string>|null */
    private ?array $brandOptions = null;

    public static function getNavigationGroup(): ?string
    {
        return __('odoo.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('odoo.navigation.brands');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::source() !== null;
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && app(ConnectorAuthorization::class)->canSafeRead($user, app(WorkspaceContext::class)->current());
    }

    public function getTitle(): string|Htmlable
    {
        return __('odoo.brands.page_title');
    }

    public function mount(): void
    {
        $this->fillForm();
    }

    public function form(Schema $schema): Schema
    {
        $fields = [];

        foreach ($this->rows() as $row) {
            $fields[] = Select::make('brands.b'.$row['external_id'])
                ->label($row['name'])
                ->helperText(fn (): string => $this->rowHint($row['external_id']))
                ->placeholder(__('odoo.brands.placeholder'))
                ->searchable()
                ->getSearchResultsUsing(fn (string $search): array => $this->searchBrands($row['name'], $search))
                ->options(fn (): array => $this->searchBrands($row['name'], ''))
                ->getOptionLabelUsing(fn (?string $value): ?string => match ($value) {
                    OdooBrandMappingService::CREATE => __('odoo.brands.create_option', ['name' => $row['name']]),
                    OdooBrandMappingService::NOT_BRAND => __('odoo.brands.not_brand_option'),
                    default => $this->brandOptions()[$value] ?? $value,
                });
        }

        return $schema
            ->components([
                Section::make(__('odoo.brands.section_title'))
                    ->description(__('odoo.brands.section_description'))
                    ->schema($fields)
                    ->columns(2),
            ])
            ->disabled(! $this->userCanManage())
            ->statePath('data');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->productsWithNotBrands()->with('brand'))
            ->heading(__('odoo.brands.wrong_products.heading'))
            ->description(__('odoo.brands.wrong_products.description'))
            ->columns([
                TextColumn::make('sku')
                    ->label(__('odoo.brands.wrong_products.sku'))
                    ->searchable(),
                TextColumn::make('name')
                    ->label(__('odoo.brands.wrong_products.name'))
                    ->wrap()
                    ->searchable(),
                TextColumn::make('brand.name')
                    ->label(__('odoo.brands.wrong_products.brand')),
                TextColumn::make('lifecycle_status')
                    ->label(__('odoo.brands.wrong_products.status'))
                    ->formatStateUsing(fn (ProductLifecycleStatus $state): string => $state->label()),
            ])
            ->recordUrl(fn (Product $record): ?string => ProductResource::canEdit($record)
                ? ProductResource::getUrl('edit', ['record' => $record])
                : null)
            ->defaultSort('id')
            ->paginated([10, 25, 50]);
    }

    public function hasProductsWithNotBrands(): bool
    {
        return ProductResource::canViewAny() && $this->productsWithNotBrands()->exists();
    }

    /** @return Builder<Product> */
    private function productsWithNotBrands(): Builder
    {
        $source = self::source();

        return $source === null || ! ProductResource::canViewAny()
            ? Product::query()->whereRaw('1 = 0')
            : app(OdooBrandMappingService::class)->productsWithNotBrands($source);
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('createMissing')
                ->label(__('odoo.brands.actions.create_missing'))
                ->color('gray')
                ->visible(fn (): bool => $this->userCanManage() && $this->rows() !== [])
                ->action(function (): void {
                    foreach ($this->data['brands'] ?? [] as $key => $value) {
                        if (blank($value)) {
                            $this->data['brands'][$key] = OdooBrandMappingService::CREATE;
                        }
                    }

                    Notification::make()->title(__('odoo.brands.notifications.review_and_save'))->info()->send();
                }),
        ];
    }

    public function save(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $this->userCanManage(), 403);
        $source = self::source();
        abort_if($source === null, 404);

        $choices = [];

        foreach ($this->form->getState()['brands'] ?? [] as $key => $value) {
            $choices[substr((string) $key, 1)] = filled($value) ? (string) $value : null;
        }

        $result = app(OdooBrandMappingService::class)->confirm(
            $user,
            app(WorkspaceContext::class)->current(),
            $source,
            $choices,
        );

        $this->rows = null;
        $this->brandOptions = null;
        $this->flushCachedTableRecords();
        $this->fillForm();

        Notification::make()
            ->title(__('odoo.brands.notifications.saved', ['saved' => $result['saved'], 'filled' => $result['filled']]))
            ->success()
            ->send();
    }

    public function userCanManage(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && app(OdooBrandMappingService::class)->canManage($user, app(WorkspaceContext::class)->current());
    }

    /** @return list<array{external_id: string, name: string, products: int, brand_id: ?string, suggested_brand_id: ?string, not_brand: bool}> */
    public function rows(): array
    {
        $source = self::source();

        return $this->rows ??= $source === null ? [] : app(OdooBrandMappingService::class)->rows($source);
    }

    private function fillForm(): void
    {
        $state = [];

        foreach ($this->rows() as $row) {
            $state['b'.$row['external_id']] = $row['not_brand']
                ? OdooBrandMappingService::NOT_BRAND
                : ($row['brand_id'] ?? $row['suggested_brand_id']);
        }

        $this->form->fill(['brands' => $state]);
    }

    /** Read when rendered, so the status is right after saving in the same request too. */
    private function rowHint(string $externalId): string
    {
        $row = array_column($this->rows(), null, 'external_id')[$externalId] ?? null;

        if ($row === null) {
            return '';
        }

        $status = match (true) {
            $row['not_brand'] => __('odoo.brands.status.not_brand'),
            $row['brand_id'] !== null => __('odoo.brands.status.confirmed'),
            $row['suggested_brand_id'] !== null => __('odoo.brands.status.suggested'),
            default => __('odoo.brands.status.missing'),
        };

        return __('odoo.brands.products_count', ['count' => $row['products']]).' · '.$status;
    }

    /** @return array<string, string> */
    private function searchBrands(string $odooName, string $search): array
    {
        $needle = mb_strtolower(trim($search));
        $found = array_filter(
            $this->brandOptions(),
            static fn (string $name): bool => $needle === '' || str_contains(mb_strtolower($name), $needle),
        );

        return [
            OdooBrandMappingService::CREATE => __('odoo.brands.create_option', ['name' => $odooName]),
            OdooBrandMappingService::NOT_BRAND => __('odoo.brands.not_brand_option'),
        ]
            + array_slice($found, 0, 50, true);
    }

    /** @return array<string, string> */
    private function brandOptions(): array
    {
        return $this->brandOptions ??= app(BrandManager::class)
            ->selectableOptions((string) app(WorkspaceContext::class)->current()->id);
    }

    private static function source(): ?DataSource
    {
        return app(OdooDataSourceLocator::class)->forWorkspace(app(WorkspaceContext::class)->current());
    }
}
