<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Enums\ContentRule;
use App\Enums\TextProposalState;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Support\BuyerVoiceActions;
use App\Filament\Resources\ProductResource\Support\ProductTextActions;
use App\Models\ProductTextProposal;
use App\Models\ProductTextRun;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\Texts\TextRules;
use App\Services\Ai\Texts\TextWork;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** Proposed texts of many products: what is there now, what is proposed, and one decision for all of them. */
class ReviewProductTexts extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = ProductResource::class;

    /** @var array<string, true>|null shown texts whose product has changed since */
    private ?array $outdated = null;

    protected string $view = 'filament.resources.product-resource.pages.review-product-texts';

    public static function canAccess(array $parameters = []): bool
    {
        return BuyerVoiceActions::isAllowed();
    }

    /** Number for the button in the list of products. */
    public static function waiting(): ?string
    {
        $count = ProductTextProposal::query()->where('state', TextProposalState::Proposed)->count();

        return $count === 0 ? null : (string) $count;
    }

    public function getTitle(): string|Htmlable
    {
        return __('ai.texts.review.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('ai.texts.review.subtitle');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('accept_checked')
                ->label(fn (): string => __('ai.texts.actions.accept_checked', ['count' => count($this->checked())]))
                ->icon('heroicon-o-check')
                ->requiresConfirmation()
                ->modalDescription(__('ai.texts.review.accept_checked_hint'))
                ->visible(fn (): bool => $this->checked() !== [])
                // Texts that appear while the window is open were not counted in it.
                ->fillForm(fn (): array => ['ids' => $this->checked()])
                ->schema([Hidden::make('ids')])
                ->action(function (array $data): void {
                    $ids = $this->work()->checked(self::workspace(), array_values(array_filter((array) ($data['ids'] ?? []), is_string(...))));
                    $this->report('accepted', $this->work()->accept(self::workspace(), self::user(), $ids), count($ids));
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $channels = app(TextRules::class)->channels(self::workspace());

        return $table
            ->query(ProductTextProposal::query()->with('product:id,workspace_id,name,sku'))
            ->defaultSort('created_at', 'desc')
            ->striped()
            ->columns([
                TextColumn::make('product.name')
                    ->label(__('ai.texts.review.product'))
                    ->description(static fn (ProductTextProposal $record): ?string => $record->product?->sku)
                    ->url(static fn (ProductTextProposal $record): string => ProductResource::getUrl('edit', ['record' => $record->product_id]))
                    ->searchable(['name', 'sku'])
                    ->wrap(),
                TextColumn::make('field')
                    ->label(__('ai.texts.review.text'))
                    ->formatStateUsing(static fn (ProductTextProposal $record): string => ContentRule::from($record->field->value)->label())
                    ->description(static fn (ProductTextProposal $record): string => implode(', ', array_filter([
                        __('ai.language.'.$record->locale),
                        $record->connector_account_id === null ? null : ($channels[$record->connector_account_id] ?? __('ai.texts.levels.channel')),
                    ])))
                    ->wrap(),
                TextColumn::make('before')
                    ->label(__('ai.texts.review.now'))
                    ->state(static fn (ProductTextProposal $record): HtmlString => self::text($record->before, __('ai.texts.origin.none')))
                    ->wrap(),
                TextColumn::make('text')
                    ->label(__('ai.texts.review.proposed'))
                    ->state(static fn (ProductTextProposal $record): HtmlString => self::text($record->text, $record->reason === null ? '' : __('ai.texts.reasons.'.$record->reason)))
                    ->description(fn (ProductTextProposal $record): ?HtmlString => filled($record->text) && ($reason = $this->reason($record)) !== null
                        ? new HtmlString('<span class="text-warning-700 dark:text-warning-400">'.e(__('ai.texts.reasons.'.$reason)).'</span>') : null)
                    ->width('40%')
                    ->wrap(),
                TextColumn::make('state')
                    ->label(__('ai.texts.review.state'))
                    ->badge()
                    ->formatStateUsing(static fn (TextProposalState $state): string => $state->label())
                    ->color(static fn (TextProposalState $state): string => $state->color()),
            ])
            ->filters([
                SelectFilter::make('state')->label(__('ai.texts.review.state'))->default(TextProposalState::Proposed->value)
                    ->options(collect(TextProposalState::cases())->mapWithKeys(static fn (TextProposalState $state): array => [$state->value => $state->label()])->all()),
                SelectFilter::make('field')->label(__('ai.texts.review.text'))
                    ->options(collect(ContentRule::texts())->mapWithKeys(static fn (ContentRule $rule): array => [$rule->value => $rule->label()])->all()),
                SelectFilter::make('locale')->label(__('ai.texts.review.language'))->options(ProductTextActions::languages()),
                SelectFilter::make('product_text_run_id')->label(__('ai.texts.review.run'))
                    ->options(fn (): array => $this->runs()->mapWithKeys(static fn (ProductTextRun $run): array => [$run->id => self::nameOf($run)])->all()),
            ])
            ->recordActions([
                Action::make('compare')
                    ->label(__('ai.texts.actions.compare'))
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalHeading(static fn (ProductTextProposal $record): string => (string) $record->product?->name)
                    ->modalContent(fn (ProductTextProposal $record) => view('filament.products.text-comparison', ['proposal' => $record, 'reason' => $this->reason($record)]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('ai.texts.actions.close')),
            ])
            ->toolbarActions([
                $this->bulk('accept', 'accepted', 'primary')
                    ->requiresConfirmation()
                    ->modalDescription(fn (Collection $records): string => $this->warning($records)),
                $this->bulk('decline', 'declined', 'gray'),
                $this->bulk('undo', 'undone', 'gray')->requiresConfirmation(),
            ])
            ->emptyStateHeading(__('ai.texts.review.empty'))
            ->emptyStateDescription(__('ai.texts.review.empty_hint'))
            // Texts appear one product after another.
            ->poll(fn (): ?string => $this->runs()->contains(static fn (ProductTextRun $run): bool => $run->finished_at === null) ? '10s' : null);
    }

    /** @return Collection<int, ProductTextRun> */
    protected function runs(): Collection
    {
        return ProductTextRun::query()->withCount(['proposals as proposed' => static fn (Builder $query) => $query->where('state', TextProposalState::Proposed)])
            ->latest()->limit(10)->get();
    }

    protected static function nameOf(ProductTextRun $run): string
    {
        return __('ai.texts.review.run_name', ['date' => $run->created_at->timezone('Europe/Kyiv')->format('d.m.Y H:i'), 'count' => $run->products]);
    }

    /** @return list<string> checked texts of the list as it is filtered now */
    private function checked(): array
    {
        return $this->work()->checked(self::workspace(), $this->getFilteredTableQuery()?->pluck('id')->all() ?? []);
    }

    private function reason(ProductTextProposal $proposal): ?string
    {
        if ($proposal->state !== TextProposalState::Proposed) {
            return $proposal->reason;
        }
        $this->outdated ??= array_fill_keys($this->work()->outdated(self::workspace(), collect($this->getTableRecords()->items())), true);

        return isset($this->outdated[$proposal->id]) ? 'outdated' : $proposal->reason;
    }

    /** What a person takes knowingly, not together with the checked ones. */
    private function warning(Collection $records): string
    {
        $waiting = $records->where('state', TextProposalState::Proposed);

        return implode(' ', array_filter([
            __('ai.texts.review.accept_chosen', ['count' => $waiting->count()]),
            ($count = $waiting->whereNotNull('before')->count()) === 0 ? null : __('ai.texts.review.accept_replaces', ['count' => $count]),
            ($count = $waiting->whereNotNull('reason')->count()) === 0 ? null : __('ai.texts.review.accept_doubtful', ['count' => $count]),
        ]));
    }

    private function bulk(string $method, string $message, string $color): BulkAction
    {
        return BulkAction::make($method)
            ->label(__('ai.texts.actions.'.$method.'_chosen'))
            ->color($color)
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records) use ($method, $message): void {
                $this->report($message, $this->work()->{$method}(self::workspace(), self::user(), $records->modelKeys()), $records->count());
            });
    }

    private function report(string $message, int $done, int $asked): void
    {
        $this->outdated = null;
        Notification::make()->title(__('ai.texts.notifications.'.$message, ['count' => $done]))
            ->body($done < $asked ? __('ai.texts.notifications.left', ['count' => $asked - $done]) : null)
            ->status($done < $asked ? 'warning' : 'success')->send();
    }

    private static function text(?string $html, string $empty): HtmlString
    {
        return new HtmlString(blank($html)
            ? '<span class="text-gray-500 dark:text-gray-400">'.e($empty).'</span>'
            : e(Str::limit(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html))))), 220)));
    }

    private function work(): TextWork
    {
        return app(TextWork::class);
    }

    private static function workspace(): Workspace
    {
        return app(WorkspaceContext::class)->current();
    }

    private static function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && self::canAccess(), 403);

        return $user;
    }
}
