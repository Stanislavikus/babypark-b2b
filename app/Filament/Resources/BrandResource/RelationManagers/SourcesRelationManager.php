<?php

namespace App\Filament\Resources\BrandResource\RelationManagers;

use App\Enums\BrandSourceState;
use App\Filament\Resources\BrandResource;
use App\Models\BrandSource;
use App\Models\Category;
use App\Models\User;
use App\Services\Catalog\Brands\BrandAddress;
use App\Services\Catalog\Brands\BrandCategories;
use App\Services\Catalog\Brands\BrandSourceRegistry;
use App\Support\Workspace\WorkspaceContext;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

/**
 * Addresses the platform trusts as pages of the manufacturer. Each serves all categories or some of them.
 * A decision works at once, without saving the card.
 */
class SourcesRelationManager extends RelationManager
{
    protected static string $relationship = 'sources';

    protected static bool $isLazy = false;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('brand_card.sources');
    }

    #[On('brand-sources-changed')]
    public function refreshSources(): void
    {
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('brand_card.sources'))
            ->description(__('brand_card.sources_help'))
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query
                ->with(['categories' => static fn ($categories) => $categories->withoutGlobalScopes()])
                ->orderByRaw("case state when 'confirmed' then 0 when 'proposed' then 1 else 2 end")->orderByDesc('for_all_categories')->orderBy('host')->orderBy('path'))
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('for_all_categories')
                    ->label(__('brand_card.source_categories'))
                    ->state(fn (BrandSource $record): string => $record->for_all_categories
                        ? __('brand_card.all_categories')
                        : (implode(', ', $record->categories->map(static fn (Category $category): string => $category->nameFor(app()->getLocale()))->all()) ?: __('brand_card.no_categories')))
                    ->color(static fn (BrandSource $record): ?string => ! $record->for_all_categories && $record->categories->isEmpty() ? 'danger' : null)
                    ->weight('semibold')
                    ->wrap(),
                TextColumn::make('host')
                    ->label(__('brand_card.source_address'))
                    ->formatStateUsing(static fn (BrandSource $record): string => $record->address()?->text() ?? $record->host)
                    ->url(static fn (BrandSource $record): string => $record->link(), shouldOpenInNewTab: true)
                    ->color('primary')
                    ->description(static fn (BrandSource $record): string => implode(' · ', array_filter([
                        __('brand_card.'.($record->path === '' ? 'whole_site' : 'one_section')),
                        $record->note ?? __('brand_card.reason.'.$record->reason->value, ['site' => $record->linked_from]),
                    ])))
                    ->wrap(),
                ToggleColumn::make('takes_facts')
                    ->label(__('brand_card.takes_facts'))
                    ->disabled(static fn (BrandSource $record): bool => $record->state !== BrandSourceState::Confirmed || ! BrandResource::canManageCurrentWorkspaceProducts())
                    ->updateStateUsing(fn (BrandSource $record, bool $state) => $this->change($record, takesFacts: $state)),
                ToggleColumn::make('for_buyers')
                    ->label(__('brand_card.for_buyers'))
                    ->tooltip(static fn (BrandSource $record): ?string => $record->for_all_categories ? __('brand_card.for_buyers_common') : null)
                    // For all categories the buyer sees the common site of the card, so there is one owner of that address.
                    ->getStateUsing(fn (BrandSource $record): bool => $record->for_all_categories
                        ? BrandAddress::parse($this->getOwnerRecord()->website_url)?->text() === $record->address()?->text() : $record->for_buyers)
                    ->disabled(static fn (BrandSource $record): bool => $record->for_all_categories || $record->state !== BrandSourceState::Confirmed || ! BrandResource::canManageCurrentWorkspaceProducts())
                    ->updateStateUsing(fn (BrandSource $record, bool $state) => $this->change($record, forBuyers: $state)),
                TextColumn::make('state')
                    ->label(__('brand_card.source_state_column'))
                    ->formatStateUsing(static fn (BrandSourceState $state): string => $state->label())
                    ->color(static fn (BrandSourceState $state): string => $state->color())
                    ->badge(),
            ])
            ->filters([
                SelectFilter::make('state')->label(__('brand_card.source_state_column'))->multiple()
                    ->options(collect(BrandSourceState::cases())->mapWithKeys(static fn (BrandSourceState $state): array => [$state->value => $state->label()])->all())
                    ->indicateUsing(static fn (): array => [])
                    ->default([BrandSourceState::Confirmed->value, BrandSourceState::Proposed->value]),
            ])
            ->headerActions([
                Action::make('add_source')
                    ->label(__('brand_card.add_source'))
                    ->icon('heroicon-o-plus')
                    ->color('gray')
                    ->visible(BrandResource::canManageCurrentWorkspaceProducts(...))
                    ->modalDescription(__('brand_card.add_source_help'))
                    ->modalSubmitActionLabel(__('brand_card.save'))
                    ->schema([
                        TextInput::make('url')->label(__('brand_card.source_address'))->placeholder('https://')->required()->maxLength(500)
                            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                                if (BrandAddress::parse((string) $value) === null) {
                                    $fail(__('brand_card.errors.address'));
                                }
                            }),
                        ...$this->useFields(),
                    ])
                    ->action(function (array $data, Action $action): void {
                        $this->attempt(fn () => app(BrandSourceRegistry::class)->add(self::actor(), app(WorkspaceContext::class)->current(), $this->getOwnerRecord(), $data['url'],
                            self::categoryIds($data), (bool) $data['takes_facts'], (bool) ($data['for_buyers'] ?? false)), $action);
                    }),
            ])
            ->recordActions([
                Action::make('edit_source')
                    ->label(__('brand_card.source_action.edit'))
                    ->icon('heroicon-o-pencil-square')
                    ->iconButton()
                    ->color('gray')
                    ->visible(static fn (BrandSource $record): bool => $record->state !== BrandSourceState::Rejected && BrandResource::canManageCurrentWorkspaceProducts())
                    ->modalSubmitActionLabel(__('brand_card.save'))
                    ->modalHeading(static fn (BrandSource $record): string => $record->address()?->text() ?? $record->host)
                    ->fillForm(static fn (BrandSource $record): array => [
                        'categories' => $record->categories->modelKeys(),
                        'takes_facts' => $record->state === BrandSourceState::Proposed || $record->takes_facts,
                        'for_buyers' => $record->for_buyers,
                    ])
                    ->schema(fn (BrandSource $record): array => $this->useFields($record->categories->modelKeys()))
                    ->action(function (BrandSource $record, array $data, Action $action): void {
                        $this->attempt(fn () => app(BrandSourceRegistry::class)->change(self::actor(), app(WorkspaceContext::class)->current(), $record,
                            self::categoryIds($data), (bool) $data['takes_facts'], (bool) ($data['for_buyers'] ?? false)), $action);
                    }),
                $this->decision('confirm', BrandSourceState::Confirmed)->visible(static fn (BrandSource $record): bool => $record->state === BrandSourceState::Proposed),
                $this->decision('reject', BrandSourceState::Rejected)->color('gray')->visible(static fn (BrandSource $record): bool => $record->state !== BrandSourceState::Rejected),
                $this->decision('return', BrandSourceState::Proposed)->color('gray')->visible(static fn (BrandSource $record): bool => $record->state === BrandSourceState::Rejected),
            ])
            ->emptyStateHeading(__('brand_card.no_sources'))
            ->emptyStateDescription(__('brand_card.no_sources_help'));
    }

    /**
     * @param  list<int>  $also
     * @return list<Field>
     */
    private function useFields(array $also = []): array
    {
        return [
            Select::make('categories')->label(__('brand_card.source_categories'))->multiple()->live()
                ->options(fn (): array => BrandCategories::options($this->getOwnerRecord(), $also))
                ->placeholder(__('brand_card.all_categories'))
                ->helperText(__('brand_card.source_categories_help')),
            Toggle::make('takes_facts')->label(__('brand_card.takes_facts'))->default(true),
            Toggle::make('for_buyers')->label(__('brand_card.for_buyers'))->helperText(__('brand_card.for_buyers_help'))
                ->visible(static fn (Get $get): bool => filled($get('categories'))),
        ];
    }

    /** @return list<int>|null null: for all categories */
    private static function categoryIds(array $data): ?array
    {
        return blank($data['categories'] ?? null) ? null : array_map(intval(...), array_values($data['categories']));
    }

    private function change(BrandSource $source, ?bool $takesFacts = null, ?bool $forBuyers = null): void
    {
        $this->attempt(fn () => app(BrandSourceRegistry::class)->change(self::actor(), app(WorkspaceContext::class)->current(), $source,
            $source->for_all_categories ? null : $source->categories->modelKeys(), $takesFacts ?? $source->takes_facts, $forBuyers ?? $source->for_buyers));
    }

    private function decision(string $name, BrandSourceState $state): Action
    {
        return Action::make($name)->label(__('brand_card.source_action.'.$name))->authorize(BrandResource::canManageCurrentWorkspaceProducts(...))
            ->action(function (BrandSource $record) use ($state): void {
                $this->attempt(static fn () => app(BrandSourceRegistry::class)->decide(self::actor(), app(WorkspaceContext::class)->current(), $record, $state));
            });
    }

    /** What the rules refuse is told in words: a switch has no place for an error of its own. */
    private function attempt(Closure $write, ?Action $action = null): void
    {
        try {
            $write();
        } catch (ValidationException $exception) {
            Notification::make()->title(collect($exception->errors())->flatten()->first())->danger()->send();
            $action?->halt();
        }
        $this->dispatch('brand-lookup-changed');
    }

    private static function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
