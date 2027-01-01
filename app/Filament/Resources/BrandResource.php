<?php

namespace App\Filament\Resources;

use App\Filament\Resources\BrandResource\Pages\CreateBrand;
use App\Filament\Resources\BrandResource\Pages\EditBrand;
use App\Filament\Resources\BrandResource\Pages\ListBrands;
use App\Filament\Resources\BrandResource\RelationManagers\SourcesRelationManager;
use App\Filament\Resources\BrandResource\Support\BrandLookupUi;
use App\Filament\Support\MediaPreviewFrame;
use App\Filament\Support\MediaSourceArea;
use App\Filament\Support\MediaUrlSourceAction;
use App\Filament\Support\OriginalImageAssetPicker;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Catalog\Brands\BrandAddress;
use App\Services\Catalog\Brands\BrandProposals;
use App\Services\Catalog\ProductCategoryTreeOptions;
use App\Services\Media\MediaAssetSourceResolver;
use App\Services\Media\OriginalImageUrlIngestService;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Media\Exceptions\MediaIngestException;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class BrandResource extends Resource
{
    public const LIST_REFRESH_STORAGE_KEY = 'babypark:admin:brands:refresh';

    protected static ?string $model = Brand::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-swatch';

    protected static string|\UnitEnum|null $navigationGroup = 'Каталог';

    protected static ?string $modelLabel = 'бренд';

    protected static ?string $pluralModelLabel = 'Бренди';

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->schema([
                ...BrandLookupUi::notices(),
                TextInput::make('name')
                    ->label('Назва')
                    ->required()
                    ->maxLength(255),
                Select::make('country_code')
                    ->label(__('brand_card.country'))
                    ->placeholder(__('brand_card.country_placeholder'))
                    ->options(static fn (): array => BrandLookupUi::countries())
                    ->searchable()
                    ->belowContent(BrandLookupUi::foundCountry()),
                Group::make([
                    TextInput::make('website_url')
                        ->label(__('brand_card.website'))
                        ->placeholder('https://')
                        ->maxLength(512)
                        ->live(onBlur: true)
                        ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                            if (filled($value) && BrandAddress::parse((string) $value) === null) {
                                $fail(__('brand_card.errors.address'));
                            }
                        })
                        ->belowContent(BrandLookupUi::foundSites()),
                    Checkbox::make('site_takes_facts')
                        ->label(__('brand_card.takes_facts_from_site'))
                        ->default(true)
                        ->afterStateHydrated(static fn (Checkbox $component) => $component->state(true))
                        // Only a new address needs the answer; later it is changed in the table of sites.
                        ->visible(static fn (Get $get, ?Brand $record): bool => filled($get('website_url')) && trim((string) $get('website_url')) !== (string) $record?->website_url),
                ]),
                Textarea::make('short_description')
                    ->label('Короткий опис бренду')
                    ->placeholder(__('brand_card.optional'))
                    ->rows(3)
                    ->maxLength(2000),
                Select::make('category_id')
                    ->label(__('categories_page.brand_category'))
                    ->helperText(__('categories_page.brand_category_hint'))
                    ->options(static fn (): array => app(ProductCategoryTreeOptions::class)->options((string) app(WorkspaceContext::class)->id()))
                    ->searchable()
                    ->hiddenOn('create'),
                Toggle::make('is_active')
                    ->label('Активний')
                    ->helperText('Неактивний бренд залишається у Master і на існуючих товарах, але не пропонується для нового призначення.')
                    ->default(true)
                    ->columnSpanFull(),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
            Group::make([
                Section::make(__('media_ui.section'))
                    ->extraAttributes(['class' => 'bp-brand-media-section'])
                    ->description(fn (Get $get, ?Brand $record): string => self::formLogoAsset($get, $record) instanceof MediaAsset ? __('media_ui.one_image') : __('media_ui.zero_images'))
                    ->schema([
                        Text::make('Поточне зображення')
                            ->weight(FontWeight::SemiBold)
                            ->visible(fn (Get $get, ?Brand $record): bool => self::formLogoAsset($get, $record) instanceof MediaAsset),
                        Group::make([
                            Group::make([
                                MediaPreviewFrame::entry(
                                    ImageEntry::make('logo_preview')
                                        ->label('Поточне зображення')
                                        ->hiddenLabel()
                                        ->state(fn (Get $get, ?Brand $record): ?string => app(MediaAssetSourceResolver::class)->sourceReference(self::formLogoAsset($get, $record)))
                                        ->defaultImageUrl(fn (): string => 'data:image/svg+xml,'.rawurlencode(ProductResource::placeholderSvg(160))),
                                    MediaPreviewFrame::BRAND_FORM,
                                ),
                                Actions::make([
                                    Action::make('remove_logo')
                                        ->label('Прибрати логотип')
                                        ->tooltip('Прибрати логотип')
                                        ->icon('heroicon-m-x-mark')
                                        ->iconButton()
                                        ->color('gray')
                                        ->visible(fn (Get $get, ?Brand $record): bool => $record instanceof Brand
                                            && filled($get('logo_media_asset_id'))
                                            && (string) $get('logo_media_asset_id') === (string) $record->logo_media_asset_id
                                            && blank($get('logo_upload')))
                                        ->action(function (Set $set): void {
                                            // Stage an unlink on Save; do not delete the MediaAsset Original.
                                            $set('logo_media_asset_id', null);
                                            $set('logo_upload', null);
                                        }),
                                ])->extraAttributes(['class' => 'bp-brand-media-current-dismiss']),
                            ])->columns(1)->extraAttributes(['class' => 'bp-brand-media-current-image']),
                            Group::make([
                                TextEntry::make('logo_file')
                                    ->label('Файл')
                                    ->state(function (Get $get, ?Brand $record): string {
                                        $asset = self::formLogoAsset($get, $record);

                                        return $asset instanceof MediaAsset ? MediaAssetResource::displayName($asset) : '—';
                                    })
                                    ->columnSpanFull(),
                                TextEntry::make('logo_dimensions')
                                    ->label('Розмір')
                                    ->state(function (Get $get, ?Brand $record): string {
                                        $asset = self::formLogoAsset($get, $record);

                                        return $asset instanceof MediaAsset ? MediaAssetResource::dimensions($asset) : '—';
                                    }),
                                TextEntry::make('logo_megapixels')
                                    ->label('Мегапікселі')
                                    ->state(function (Get $get, ?Brand $record): string {
                                        $asset = self::formLogoAsset($get, $record);

                                        return $asset instanceof MediaAsset ? MediaAssetResource::megapixels($asset) : '—';
                                    }),
                                TextEntry::make('logo_byte_size')
                                    ->label('Вага')
                                    ->state(function (Get $get, ?Brand $record): string {
                                        $asset = self::formLogoAsset($get, $record);

                                        return $asset instanceof MediaAsset ? MediaAssetResource::formatBytes($asset->byte_size) : '—';
                                    }),
                                TextEntry::make('logo_mime_type')
                                    ->label('Формат')
                                    ->state(function (Get $get, ?Brand $record): string {
                                        $asset = self::formLogoAsset($get, $record);

                                        return $asset instanceof MediaAsset && filled($asset->mime_type) ? (string) $asset->mime_type : '—';
                                    }),
                            ])->columns(2)
                                ->extraAttributes(['class' => 'bp-brand-media-current-metadata']),
                        ])
                            ->columns([
                                'default' => 1,
                                'md' => 2,
                            ])
                            ->extraAttributes(['class' => 'bp-brand-media-current-layout'])
                            ->columnSpanFull()
                            ->visible(fn (Get $get, ?Brand $record): bool => self::formLogoAsset($get, $record) instanceof MediaAsset),
                        BrandLookupUi::logos(),
                        MediaSourceArea::make([
                            // A library/URL selection previews its existing canonical Original,
                            // never creating a second upload or MediaAsset identity.
                            ImageEntry::make('pending_logo_source')
                                ->hiddenLabel()
                                ->state(fn (Get $get): ?string => app(MediaAssetSourceResolver::class)
                                    ->sourceReference(self::selectedLogoAsset($get)))
                                ->visible(fn (Get $get, ?Brand $record): bool => blank($get('logo_upload'))
                                    && self::selectedLogoAsset($get) instanceof MediaAsset
                                    && (string) $get('logo_media_asset_id') !== (string) ($record?->logo_media_asset_id ?? ''))
                                ->extraAttributes(['class' => 'bp-brand-media-candidate']),
                            Actions::make([
                                Action::make('cancel_pending_logo')
                                    ->label(__('media_ui.cancel_pending_image'))
                                    ->tooltip(__('media_ui.cancel_pending_image'))
                                    ->icon('heroicon-m-x-mark')
                                    ->iconButton()
                                    ->color('gray')
                                    ->visible(fn (Get $get, ?Brand $record): bool => blank($get('logo_upload'))
                                        && self::selectedLogoAsset($get) instanceof MediaAsset
                                        && (string) $get('logo_media_asset_id') !== (string) ($record?->logo_media_asset_id ?? ''))
                                    ->action(function (Set $set, ?Brand $record): void {
                                        // Cancel only unsaved selection, not the canonical file.
                                        $set('logo_media_asset_id', $record?->logo_media_asset_id);
                                    }),
                            ])->extraAttributes(['class' => 'bp-brand-media-candidate-dismiss']),
                            Group::make([
                                Group::make([
                                    FileUpload::make('logo_upload')
                                        ->label(__('media_ui.upload'))
                                        // Native default panel layout can accommodate a 320px
                                        // preview without compact-mode scroller clipping.
                                        ->imagePreviewHeight('320')
                                        ->hiddenLabel()
                                        ->placeholder(__('media_ui.upload'))
                                        ->storeFiles(false)
                                        ->maxSize(20 * 1024)
                                        ->acceptedFileTypes([
                                            'image/jpeg',
                                            'image/png',
                                            'image/gif',
                                            'image/webp',
                                            'image/avif',
                                            'image/svg+xml',
                                        ])
                                        ->validationMessages([
                                            'max' => 'Файл завеликий. Максимальний розмір зображення — 20 МіБ.',
                                            'mimetypes' => 'Підтримуються JPEG, PNG, WebP, GIF, AVIF або SVG.',
                                        ])
                                        ->live()
                                        ->afterStateUpdated(function (Set $set, Get $get, mixed $state, Component $livewire, ?Brand $record): void {
                                            if ($livewire instanceof EditBrand) {
                                                $livewire->logoPostSaveNotice = null;
                                            }

                                            if (filled($state)) {
                                                $set('logo_media_asset_id', null);
                                            } elseif (blank($get('logo_media_asset_id')) && $record instanceof Brand) {
                                                // X on a pending file cancels it; it does not delete the saved logo.
                                                $set('logo_media_asset_id', $record->logo_media_asset_id);
                                            }
                                        }),
                                    View::make('filament.brand-media-upload-trigger'),
                                ])->extraAttributes(['class' => 'bp-brand-media-upload-slot']),
                                OriginalImageAssetPicker::make('logo_media_asset_id')
                                    ->label(__('media_ui.select_existing'))
                                    ->hiddenLabel()
                                    ->placeholder(null)
                                    ->live()
                                    ->afterStateUpdated(function (Set $set, mixed $state, Component $livewire): void {
                                        if ($livewire instanceof EditBrand) {
                                            $livewire->logoPostSaveNotice = null;
                                        }

                                        if (filled($state)) {
                                            $set('logo_upload', null);
                                        }
                                    })
                                    ->helperText(null)
                                    ->extraAttributes(['class' => 'bp-brand-media-picker']),
                                Actions::make([
                                    MediaUrlSourceAction::make('import_logo_from_url')
                                        ->action(function (array $data, Set $set, Component $livewire): void {
                                            $actor = auth()->user();
                                            if (($actor instanceof User) === false) {
                                                throw new AuthorizationException('This action is unauthorized.');
                                            }

                                            try {
                                                $asset = app(OriginalImageUrlIngestService::class)->ingest(
                                                    $actor,
                                                    app(WorkspaceContext::class)->current(),
                                                    (string) $data['url'],
                                                );
                                            } catch (MediaIngestException $e) {
                                                throw ValidationException::withMessages([
                                                    'mountedActions.0.data.url' => $e->getMessage(),
                                                ]);
                                            } catch (ValidationException $e) {
                                                throw ValidationException::withMessages([
                                                    'mountedActions.0.data.url' => $e->errors()['url'][0]
                                                        ?? 'Не вдалося завантажити зображення.',
                                                ]);
                                            }

                                            if ($livewire instanceof EditBrand) {
                                                $livewire->logoPostSaveNotice = null;
                                            }

                                            $set('logo_upload', null);
                                            $set('logo_media_asset_id', (string) $asset->id);
                                        }),
                                ])
                                    ->key('brand_media_url_actions')
                                    ->extraAttributes(['class' => 'bp-brand-media-url-action']),
                            ])
                                ->extraAttributes(['class' => 'bp-brand-media-actions']),
                        ]),
                        Callout::make('Зверніть увагу')
                            ->info()
                            ->description(fn (Component $livewire): ?string => $livewire instanceof EditBrand
                                ? $livewire->logoPostSaveNotice
                                : null)
                            ->visible(fn (Component $livewire): bool => $livewire instanceof EditBrand
                                && filled($livewire->logoPostSaveNotice)),
                    ])
                    ->columnSpanFull(),
                Group::make([
                    TextEntry::make('logo_source_kind')
                        ->label('Зберігання')
                        ->state(function (Get $get, ?Brand $record): string {
                            $asset = self::formLogoAsset($get, $record);

                            return $asset instanceof MediaAsset ? MediaAssetResource::sourceLabel($asset) : '—';
                        })
                        ->badge()
                        ->color(function (Get $get, ?Brand $record): string {
                            $asset = self::formLogoAsset($get, $record);

                            return $asset instanceof MediaAsset ? MediaAssetResource::sourceColor($asset) : 'gray';
                        }),
                    TextEntry::make('logo_diagnosis_status')
                        ->label('Технічний стан')
                        ->state(function (Get $get, ?Brand $record): string {
                            $asset = self::formLogoAsset($get, $record);

                            return $asset instanceof MediaAsset ? MediaAssetResource::diagnosisLabel($asset->diagnosis_status) : '—';
                        })
                        ->badge()
                        ->color(function (Get $get, ?Brand $record): string {
                            $asset = self::formLogoAsset($get, $record);

                            return $asset instanceof MediaAsset ? MediaAssetResource::diagnosisColor($asset) : 'gray';
                        }),
                    TextEntry::make('logo_created_at')
                        ->label('Додано')
                        ->state(fn (Get $get, ?Brand $record): mixed => self::formLogoAsset($get, $record)?->created_at)
                        ->dateTime('d.m.Y H:i')
                        ->placeholder('—'),
                ])
                    ->columns([
                        'default' => 1,
                        'md' => 3,
                    ])
                    ->columnSpanFull()
                    ->visible(fn (Get $get, ?Brand $record): bool => self::formLogoAsset($get, $record) instanceof MediaAsset)
                    ->extraAttributes(['class' => 'bp-brand-media-footer-metadata']),
            ])->columnSpanFull(),
        ]);
    }

    /**
     * @return array<int, Section>
     */
    public static function quickViewSchema(): array
    {
        return [
            Section::make('Бренд')->schema([
                Group::make([
                    MediaPreviewFrame::entry(
                        ImageEntry::make('logo_quick_view')
                            ->label('Логотип')
                            ->hiddenLabel()
                            ->state(fn (Brand $record): ?string => app(MediaAssetSourceResolver::class)
                                ->sourceReference($record->logo))
                            ->defaultImageUrl(fn (): string => 'data:image/svg+xml,'.rawurlencode(ProductResource::placeholderSvg(160))),
                        MediaPreviewFrame::BRAND_FORM,
                    ),
                    Group::make([
                        TextEntry::make('name')
                            ->label('Назва'),
                        TextEntry::make('products_count_quick_view')
                            ->label('Товарів')
                            ->state(fn (Brand $record): int => $record->products()->count()),
                        TextEntry::make('is_active_quick_view')
                            ->label('Стан')
                            ->state(fn (Brand $record): string => $record->is_active ? 'Активний' : 'Неактивний')
                            ->badge()
                            ->color(fn (Brand $record): string => $record->is_active ? 'success' : 'gray'),
                    ])->columns(2),
                ])->columns([
                    'default' => 1,
                    'md' => 2,
                ])->columnSpanFull(),
                Group::make([
                    TextEntry::make('country_code')
                        ->label(__('brand_card.country'))
                        ->formatStateUsing(static fn (string $state): string => BrandLookupUi::country($state))
                        ->placeholder('—'),
                    TextEntry::make('website_url')
                        ->label(__('brand_card.website'))
                        ->formatStateUsing(static fn (string $state): string => BrandLookupUi::site($state))
                        ->url(static fn (Brand $record): ?string => $record->website_url, shouldOpenInNewTab: true)
                        ->placeholder('—'),
                ])->columns(2)->columnSpanFull(),
                TextEntry::make('short_description')
                    ->label('Короткий опис бренду')
                    ->placeholder('—')
                    ->columnSpanFull(),
            ]),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                MediaPreviewFrame::column(
                    ImageColumn::make('logo_preview')
                        ->label('Лого')
                        ->state(fn (Brand $record): ?string => app(MediaAssetSourceResolver::class)->sourceReference($record->logo)
                            ?? BrandProposals::logos($record, $record->lookup)[0]['preview'] ?? null)
                        ->tooltip(static fn (Brand $record): ?string => $record->logo_media_asset_id === null && BrandProposals::logos($record, $record->lookup) !== []
                            ? __('brand_card.proposed_not_saved') : null)
                        ->defaultImageUrl(fn (): string => 'data:image/svg+xml,'.rawurlencode(ProductResource::placeholderSvg(64))),
                    MediaPreviewFrame::BRAND_LIST,
                )->extraCellAttributes(static fn (Brand $record): array => BrandProposals::logos($record, $record->lookup) !== [] ? ['class' => 'bp-brand-logo-proposed'] : []),
                TextColumn::make('name')
                    ->label('Назва')
                    ->weight(FontWeight::SemiBold)
                    ->description(static fn (Brand $record): HtmlString => BrandLookupUi::shown($record, 'country_code'))
                    ->searchable(query: static fn (Builder $query, string $search): Builder => $query->where(static fn (Builder $query): Builder => $query
                        ->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('website_url', 'like', '%'.addcslashes($search, '%_\\').'%')))
                    ->sortable(),
                TextColumn::make('website_url')
                    ->label(__('brand_card.website_column'))
                    ->state(static fn (Brand $record): HtmlString => BrandLookupUi::shown($record, 'website_url'))
                    ->html()
                    ->visibleFrom('md'),
                TextColumn::make('data_state')
                    ->label(__('brand_card.data_column'))
                    ->state(static fn (Brand $record): string => BrandLookupUi::stateLabel($record))
                    ->color(static fn (Brand $record): string => BrandLookupUi::stateColor($record))
                    ->badge(),
                TextColumn::make('products_count')
                    ->label('Товари')
                    ->counts('products')
                    ->alignEnd()
                    ->url(static fn (Brand $record): ?string => $record->products_count > 0 ? BrandLookupUi::productsUrl($record) : null)
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Активний')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
            ])
            ->filters([BrandLookupUi::filter(), BrandLookupUi::countryFilter(), TernaryFilter::make('is_active')->label('Активний')])
            ->defaultSort('products_count', 'desc')
            ->searchPlaceholder(__('brand_card.search'))
            ->recordUrl(null)
            ->recordAction(static fn (Brand $record): string => BrandLookupUi::isOpen($record) ? 'review' : 'inspect')
            ->recordClasses(static fn (Brand $record): string => 'bp-brand-row')
            ->emptyStateHeading(__('brand_card.empty'))
            ->recordActions([ActionGroup::make([
                Action::make('review')
                    ->label(__('brand_card.review'))
                    ->icon('heroicon-o-clipboard-document-check')
                    ->visible(static fn (Brand $record): bool => BrandLookupUi::isOpen($record) && self::canManageCurrentWorkspaceProducts())
                    ->action(static fn (Brand $record, Component $livewire) => $livewire->dispatch('brand-review-open', brandId: (string) $record->id)),
                Action::make('inspect')
                    ->label('Деталі')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modal(true)
                    ->slideOver()
                    ->modalWidth(Width::Large)
                    ->modalHeading(fn (Brand $record): string => $record->name)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Закрити')
                    ->schema(fn (): array => self::quickViewSchema())
                    ->extraModalFooterActions(fn (Brand $record): array => [
                        Action::make('open_full_page_footer')
                            ->label(__('brand_card.whole_card'))
                            ->icon('heroicon-m-arrow-top-right-on-square')
                            ->color('gray')
                            ->url(self::getUrl('edit', ['record' => $record]))
                            ->openUrlInNewTab()
                            ->close(),
                    ]),
                EditAction::make()
                    ->label('Змінити')
                    ->color('gray'),
            ])])
            ->toolbarActions([]);
    }

    public static function getRelations(): array
    {
        return [SourcesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBrands::route('/'),
            'create' => CreateBrand::route('/create'),
            'edit' => EditBrand::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['logo', 'lookup'])
            ->where('workspace_id', app(WorkspaceContext::class)->id());
    }

    public static function getCreateAuthorizationResponse(): Response
    {
        return self::canManageCurrentWorkspaceProducts()
            ? Response::allow()
            : Response::deny();
    }

    public static function getEditAuthorizationResponse(Model $record): Response
    {
        if (! $record instanceof Brand) {
            return Response::deny();
        }

        return (string) $record->workspace_id === app(WorkspaceContext::class)->id()
            && self::canManageCurrentWorkspaceProducts()
                ? Response::allow()
                : Response::deny();
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return Response::deny();
    }

    private static function formLogoAsset(Get $get, ?Brand $record): ?MediaAsset
    {
        if ($record instanceof Brand) {
            // Keep the persisted preview during replacement, but not after
            // an explicit pending unlink from its native remove action.
            if (blank($get('logo_media_asset_id')) && blank($get('logo_upload'))) {
                return null;
            }

            return $record->logo;
        }

        return self::selectedLogoAsset($get);
    }

    private static function selectedLogoAsset(Get $get): ?MediaAsset
    {
        $assetId = $get('logo_media_asset_id');

        if (! is_string($assetId) || $assetId === '') {
            return null;
        }

        return MediaAsset::withoutWorkspaceScope()
            ->where('workspace_id', app(WorkspaceContext::class)->id())
            ->whereNull('parent_media_asset_id')
            ->whereKey($assetId)
            ->first();
    }

    public static function canManageCurrentWorkspaceProducts(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User
            && app(WorkspaceAuthorization::class)->allows(
                $actor,
                app(WorkspaceContext::class)->current(),
                WorkspacePermissions::MANAGE_PRODUCTS,
            );
    }
}
