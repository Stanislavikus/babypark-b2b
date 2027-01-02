<?php

namespace App\Filament\Pages\Sources;

use App\Enums\ProductLifecycleStatus;
use App\Models\CategoryNodeVersion;
use App\Models\ClassificationDelivery;
use App\Models\ClassificationLink;
use App\Models\ClassificationReceiver;
use App\Models\ClassificationReconciliation;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductCategoryVersion;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\Classification\CatalogueHistory;
use App\Services\Catalog\Classification\CategoryState;
use App\Services\Catalog\ProductCategoryTreeOptions;
use App\Services\Classification\ClassificationLinks;
use App\Services\Classification\ClassificationReceivers;
use App\Services\Classification\DeliveryStatus;
use App\Services\ProductStructure\CategoryReview;
use App\Services\Sources\Odoo\OdooDataSourceLocator;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Connectors\ConnectorAuthorization;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;

/**
 * Categories for Odoo: which products take part, what was sent, what has to be looked at, and the history of one product or of the
 * tree. Odoo opens the history by the exact id of a link and a version, or of the catalogue and a version of the tree.
 */
class ManageClassification extends Page
{
    private const int SHOWN = 100;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'data-sources/odoo/categories';

    protected string $view = 'filament.pages.sources.manage-classification';

    /** Id of a link: the history of its product. */
    #[Url]
    public ?string $link = null;

    /** Version to point at, of the product or of the tree. */
    #[Url]
    public ?string $version = null;

    /** Id of our catalogue: the tree of a version. */
    #[Url]
    public ?string $catalog = null;

    public static function canAccess(): bool
    {
        return self::may(WorkspacePermissions::MANAGE_PRODUCTS) || self::managesExchange();
    }

    public function getTitle(): string|Htmlable
    {
        return __('classification.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('classification.subtitle');
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [ManageOdooDataSource::getUrl() => __('odoo.connection.page_title'), self::getUrl() => __('classification.title')];
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        $isOn = fn (): bool => $this->receiver()?->status->value !== 'off';

        return [
            Action::make('switch')
                ->label(fn (): string => __($isOn() ? 'classification.switch_off' : 'classification.switch_on'))
                ->color(fn (): string => $isOn() ? 'gray' : 'primary')
                ->requiresConfirmation(fn (): bool => ! $isOn())
                ->modalDescription(__('classification.switch_on_hint'))
                ->visible(fn (): bool => self::managesExchange() && $this->receiver() !== null)
                ->action(fn () => $this->manage(fn (ClassificationReceivers $receivers) => $isOn() ? $receivers->switchOff($this->user(), $this->receiver()) : $receivers->switchOn($this->user(), $this->receiver()))),
            Action::make('goOn')
                ->label(__('classification.go_on'))
                ->visible(fn (): bool => self::managesExchange() && $this->receiver()?->status->value === 'stopped')
                ->action(fn () => $this->manage(fn (ClassificationReceivers $receivers) => $receivers->switchOn($this->user(), $this->receiver()))),
            Action::make('access')
                ->label(__('classification.access'))
                ->color('gray')
                ->modalDescription(__('classification.access_hint'))
                ->schema([TextInput::make('key')->label(__('odoo.write.fields.api_key'))->password()->required()])
                ->visible(fn (): bool => self::managesExchange() && $this->source() !== null)
                ->action(fn (array $data) => $this->manage(fn (ClassificationReceivers $receivers) => $receivers->giveAccess($this->user(), $this->source(), trim($data['key'])))),
            Action::make('renew')
                ->label(__('classification.renew'))
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('classification.renew_hint'))
                ->visible(fn (): bool => self::managesExchange() && $this->receiver() !== null)
                ->action(fn () => $this->manage(fn (ClassificationReceivers $receivers) => $receivers->renew($this->user(), $this->receiver()))),
        ];
    }

    public function addAction(): Action
    {
        return Action::make('add')
            ->label(__('classification.add'))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => $this->categoryName((int) $arguments['category']))
            ->modalDescription(fn (array $arguments): string => __('classification.add_hint', ['count' => count($this->candidates()[(int) $arguments['category']] ?? [])]))
            ->visible(self::managesExchange())
            ->action(function (array $arguments): void {
                $receiver = $this->receiver();
                abort_if($receiver === null || ! self::managesExchange(), 403);
                $result = app(ClassificationLinks::class)->open($this->user(), $receiver, $this->candidates()[(int) $arguments['category']] ?? []);
                Notification::make()->success()->title(__('classification.added', ['count' => $result['opened']]))->send();
            });
    }

    public function repeat(): void
    {
        abort_if($this->receiver() === null, 404);
        $this->manage(fn (ClassificationReceivers $receivers) => $receivers->repeat($this->user(), $this->receiver()));
    }

    public function revoke(int $version): void
    {
        $link = $this->chosenLink();
        abort_if($link === null, 404);
        $isDone = app(CategoryReview::class)->revoke($this->user(), self::workspace(), $link->product_id, $version);
        Notification::make()->status($isDone ? 'success' : 'warning')->title(__($isDone ? 'classification.revoked' : 'categories_page.stale_one'))->send();
    }

    // Readers used by the view are protected: Livewire lets the browser call any public method and returns its result.

    protected function receiver(): ?ClassificationReceiver
    {
        $source = $this->source();

        return $source === null ? null : app(ClassificationReceivers::class)->of($source);
    }

    /** @return array{links: int, statuses: array<string, int>, reasons: array<string, int>, comparison: ClassificationReconciliation|null, isCompared: bool} */
    protected function state(ClassificationReceiver $receiver): array
    {
        $connection = $receiver->connection;
        $deliveries = ClassificationDelivery::query()->where('connection_id', $connection?->id);

        return [
            'links' => ClassificationLink::query()->where('receiver_id', $receiver->id)->where('is_open', true)->count(),
            'statuses' => (clone $deliveries)->toBase()->groupBy('status')->selectRaw('status, count(*) as number')->pluck('number', 'status')->all(),
            'reasons' => (clone $deliveries)->toBase()->whereIn('status', [DeliveryStatus::Failed->value, DeliveryStatus::Exhausted->value])->groupBy('reason')->selectRaw('reason, count(*) as number')->pluck('number', 'reason')->all(),
            'comparison' => ClassificationReconciliation::query()->where('connection_id', $connection?->id)->latest('id')->first(),
            'isCompared' => $connection?->reconciled_at !== null,
        ];
    }

    /** @return array<int, list<int>> category => products with a card in Odoo that take no part yet */
    protected function candidates(): array
    {
        $receiver = $this->receiver();

        return $receiver === null ? [] : once(fn (): array => Product::query()->where('lifecycle_status', '!=', ProductLifecycleStatus::Archived)->whereNotNull('category_id')
            ->whereIn('id', SourceRecord::query()->where('data_source_id', $receiver->data_source_id)->where('external_model', 'product.template')->whereNotNull('product_id')->select('product_id'))
            ->whereNotIn('id', ClassificationLink::query()->where('receiver_id', $receiver->id)->where('is_open', true)->select('product_id'))
            ->orderBy('id')->get(['id', 'category_id'])->groupBy('category_id')->map(static fn (Collection $products): array => $products->pluck('id')->all())->all());
    }

    /** @return Collection<int, ClassificationLink> */
    protected function links(ClassificationReceiver $receiver): Collection
    {
        return ClassificationLink::query()->where('receiver_id', $receiver->id)->where('is_open', true)->with('product:id,name,sku,category_id,category_confirmed')->latest()->limit(self::SHOWN)->get();
    }

    /** Only of this company: the id alone opens nothing. */
    protected function chosenLink(): ?ClassificationLink
    {
        return $this->link === null ? null : ClassificationLink::query()->with('product:id,name')->find($this->link);
    }

    /** @return Collection<int, ProductCategoryVersion> the latest first */
    protected function history(ClassificationLink $link): Collection
    {
        return ProductCategoryVersion::query()->where('product_id', $link->product_id)->latest('version')->limit(self::SHOWN)->get();
    }

    /** @return array<int, string> version => what has become of its request on the present connection */
    protected function sent(ClassificationLink $link): array
    {
        return ClassificationDelivery::query()->where('link_id', $link->id)->where('connection_id', $link->receiver->connection?->id)->get()
            ->mapWithKeys(static fn (ClassificationDelivery $delivery): array => [$delivery->version => __('classification.delivery.'.$delivery->status->value)])->all();
    }

    /** The path as it was then, not as it is now. */
    protected function pathAt(ProductCategoryVersion $version): string
    {
        $nodes = once(fn (): Collection => app(CatalogueHistory::class)->treeAt((string) self::workspace()->id, $version->tree_version)->keyBy('public_id'));
        $names = [];
        for ($id = $version->category_public_id; $id !== null && ($node = $nodes->get($id)) !== null && count($names) < 50; $id = $node->parent_public_id) {
            array_unshift($names, $node->name);
        }

        return $names === [] ? __('categories_page.none') : implode(' / ', $names);
    }

    protected function isRevocable(ProductCategoryVersion $version, int $last): bool
    {
        return $version->version === $last && $version->state === CategoryState::Verified && self::may(WorkspacePermissions::MANAGE_PRODUCTS);
    }

    /** @return Collection<int, CategoryNodeVersion>|null */
    protected function treeAt(): ?Collection
    {
        $workspaceId = (string) self::workspace()->id;
        $catalogue = $this->catalog === null ? null : app(CatalogueHistory::class)->catalogue($workspaceId);

        return $catalogue === null || (string) $catalogue->id !== $this->catalog ? null
            : app(CatalogueHistory::class)->treeAt($workspaceId, ctype_digit((string) $this->version) ? (int) $this->version : $catalogue->tree_version)->keyBy('public_id');
    }

    /** @return array<int, string> */
    protected function people(): array
    {
        return once(static fn (): array => User::query()->whereIn('id', ProductCategoryVersion::query()->whereNotNull('decided_by')->distinct()->select('decided_by'))->pluck('name', 'id')->all());
    }

    protected function categoryName(int $id): string
    {
        return once(static fn (): array => app(ProductCategoryTreeOptions::class)->options((string) self::workspace()->id))[$id] ?? '';
    }

    private function source(): ?DataSource
    {
        return app(OdooDataSourceLocator::class)->forWorkspace(self::workspace());
    }

    /** @param \Closure(ClassificationReceivers): mixed $action */
    private function manage(\Closure $action): void
    {
        try {
            $action(app(ClassificationReceivers::class));
        } catch (ValidationException $refused) {
            Notification::make()->warning()->title($refused->getMessage())->send();

            throw new Halt;
        }
        Notification::make()->success()->title(__('classification.done'))->send();
    }

    private static function managesExchange(): bool
    {
        $user = Auth::user();

        return $user instanceof User && app(ConnectorAuthorization::class)->canManage($user, self::workspace());
    }

    private static function may(string $permission): bool
    {
        $user = Auth::user();

        return $user instanceof User && app(WorkspaceAuthorization::class)->allows($user, self::workspace(), $permission);
    }

    private static function workspace(): Workspace
    {
        return app(WorkspaceContext::class)->current();
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
