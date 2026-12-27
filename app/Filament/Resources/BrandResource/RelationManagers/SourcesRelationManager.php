<?php

namespace App\Filament\Resources\BrandResource\RelationManagers;

use App\Enums\BrandSourceState;
use App\Filament\Resources\BrandResource;
use App\Models\BrandSource;
use App\Models\User;
use App\Services\Catalog\Brands\BrandAddress;
use App\Services\Catalog\Brands\BrandSourceRegistry;
use App\Support\Workspace\WorkspaceContext;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

/** Addresses the platform trusts as pages of the manufacturer. A decision works at once, without saving the card. */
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
                ->orderByRaw("case state when 'proposed' then 0 when 'confirmed' then 1 else 2 end")->orderBy('host')->orderBy('path'))
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('host')
                    ->label(__('brand_card.source_address'))
                    ->formatStateUsing(static fn (BrandSource $record): string => BrandAddress::parse($record->host.$record->path)?->text() ?? $record->host)
                    ->url(static fn (BrandSource $record): string => 'https://'.$record->host.$record->path, shouldOpenInNewTab: true)
                    ->color('primary')
                    ->description(static fn (BrandSource $record): string => __('brand_card.'.($record->path === '' ? 'whole_site' : 'one_section'))),
                TextColumn::make('reason')
                    ->label(__('brand_card.source_reason'))
                    ->state(static fn (BrandSource $record): string => __('brand_card.reason.'.$record->reason->value, ['site' => $record->linked_from]))
                    ->wrap(),
                TextColumn::make('language')->label(__('brand_card.source_language'))->placeholder('—'),
                TextColumn::make('state')
                    ->label(__('brand_card.source_state_column'))
                    ->formatStateUsing(static fn (BrandSourceState $state): string => $state->label())
                    ->color(static fn (BrandSourceState $state): string => $state->color())
                    ->badge(),
            ])
            ->headerActions([
                Action::make('add_source')
                    ->label(__('brand_card.add_source'))
                    ->icon('heroicon-o-plus')
                    ->color('gray')
                    ->visible(BrandResource::canManageCurrentWorkspaceProducts(...))
                    ->modalDescription(__('brand_card.add_source_help'))
                    ->schema([
                        TextInput::make('url')->label(__('brand_card.source_address'))->placeholder('https://')->required()->maxLength(500)
                            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                                if (BrandAddress::parse((string) $value) === null) {
                                    $fail(__('brand_card.errors.address'));
                                }
                            }),
                    ])
                    ->action(function (array $data): void {
                        app(BrandSourceRegistry::class)->add(self::actor(), app(WorkspaceContext::class)->current(), $this->getOwnerRecord(), $data['url']);
                    }),
            ])
            ->recordActions([
                $this->decision('confirm', BrandSourceState::Confirmed)->visible(static fn (BrandSource $record): bool => $record->state === BrandSourceState::Proposed),
                $this->decision('reject', BrandSourceState::Rejected)->color('gray')->visible(static fn (BrandSource $record): bool => $record->state !== BrandSourceState::Rejected),
                $this->decision('return', BrandSourceState::Proposed)->color('gray')->visible(static fn (BrandSource $record): bool => $record->state === BrandSourceState::Rejected),
            ])
            ->emptyStateHeading(__('brand_card.no_sources'))
            ->emptyStateDescription(__('brand_card.no_sources_help'));
    }

    private function decision(string $name, BrandSourceState $state): Action
    {
        return Action::make($name)->label(__('brand_card.source_action.'.$name))->authorize(BrandResource::canManageCurrentWorkspaceProducts(...))
            ->action(function (BrandSource $record) use ($state): void {
                app(BrandSourceRegistry::class)->decide(self::actor(), app(WorkspaceContext::class)->current(), $record, $state);
                $this->dispatch('brand-lookup-changed');
            });
    }

    private static function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
