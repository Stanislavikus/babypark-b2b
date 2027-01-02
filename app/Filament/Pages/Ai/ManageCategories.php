<?php

namespace App\Filament\Pages\Ai;

use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\ProductCategoryTreeOptions;
use App\Services\ProductStructure\CategoryReview;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/** Which category a product belongs to: proposals to accept, one question for each cause, changes to take back. */
class ManageCategories extends Page
{
    protected const TABS = ['proposals', 'questions', 'confirm', 'changes'];

    protected const SHOWN = 100;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'ai/categories';

    protected string $view = 'filament.pages.ai.manage-categories';

    #[Url]
    public string $tab = 'proposals';

    /** @var array<string, mixed> question or product => category chosen on the screen */
    public array $answers = [];

    /** @var array<int, bool> products a person has left out of the next confirmation */
    public array $excluded = [];

    /**
     * What was on the screen when a person pressed a button: group => product => version of its category. Nothing else is decided about.
     *
     * @var array<string, array<int|string, array<int, int>>>
     */
    #[Locked]
    public array $viewed = [];

    /** @var array<string, mixed> what was read in this request */
    private array $read = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && ManageAi::canAccess()
            && app(WorkspaceAuthorization::class)->allows($user, self::workspace(), WorkspacePermissions::MANAGE_PRODUCTS);
    }

    public function getTitle(): string|Htmlable
    {
        return __('categories_page.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('categories_page.subtitle');
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [ManageAi::getUrl() => __('ai.page.title'), __('categories_page.title')];
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('acceptAll')
                ->label(fn (): string => __('categories_page.accept_all', ['count' => $this->waiting()]))
                ->requiresConfirmation()
                ->modalDescription(__('categories_page.accept_all_hint'))
                ->visible(fn (): bool => $this->waiting() > 0)
                ->action(fn () => $this->accept(array_keys($this->viewed['proposals'] ?? []))),
        ];
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        // While a question of the page is open, the answer is about what was on the screen before it.
        if ($this->mountedActions === []) {
            $versions = static fn (array $groups): array => array_map(static fn (array $rows): array => array_column($rows, 'version', 'id'), $groups);
            $this->viewed = [
                'proposals' => $versions(array_map(static fn (array $group): array => $group['products'], $this->state()['proposals'])),
                'questions' => $versions(array_map(static fn (array $question): array => $question['products'], $this->state()['questions'])),
                'confirm' => $versions(array_map(static fn (array $rows): array => array_slice($rows, 0, self::SHOWN), $this->state()['unchecked'])),
                'changes' => $versions([$this->changes()]),
            ];
        }

        return parent::getViewData();
    }

    public function acceptGroup(string $key): void
    {
        abort_unless(isset($this->viewed['proposals'][$key]), 404);
        $this->accept([$key]);
    }

    public function acceptOne(int $product): void
    {
        foreach ($this->viewed['proposals'] ?? [] as $key => $versions) {
            if (isset($versions[$product])) {
                $this->accept([$key], $product);
            }
        }
    }

    /** The name speaks for another category, but a person knows better. */
    public function keep(int $product): void
    {
        $this->choose($product, null, __('categories_page.kept'));
    }

    public function answer(string $key): void
    {
        $question = $this->state()['questions'][$key] ?? null;
        $viewed = $this->viewed['questions'][$key] ?? null;
        abort_if($viewed === null, 404);
        $category = $this->chosen($key);
        if ($category === null) {
            return;
        }
        if ($question === null) {
            $this->done(__('categories_page.stale_one'), isGood: false);

            return;
        }
        if ($question['cause'] === 'product') {
            $this->choose((int) $question['key'], $category, __('categories_page.answered', ['count' => 1]));

            return;
        }
        match ($question['cause']) {
            'type' => $this->review()->answerType($this->user(), self::workspace(), $question['key'], $category),
            'brand' => $this->review()->answerBrand($this->user(), self::workspace(), $question['key'], $category),
        };
        // The answer is a rule about these products already. Each of them is confirmed on its own tab.
        $result = $this->review()->accept($this->user(), self::workspace(), array_map(static fn (int $version): array => ['to' => $category, 'version' => $version], $viewed));
        $this->report('categories_page.answered', $result);
    }

    public function answerProduct(int $product): void
    {
        $category = $this->chosen('product-'.$product);
        if ($category !== null) {
            $this->choose($product, $category, __('categories_page.answered', ['count' => 1]));
        }
    }

    public function confirmGroup(int $category): void
    {
        $viewed = array_diff_key($this->viewed['confirm'][$category] ?? [], array_filter($this->excluded));
        if ($viewed === []) {
            $this->done(__('categories_page.nothing_chosen'), isGood: false);

            return;
        }
        $this->decide(fn () => $this->report('categories_page.confirmed', $this->review()->confirm($this->user(), self::workspace(), $category, $viewed)));
        $this->excluded = [];
    }

    public function undo(int $product): void
    {
        $this->report('categories_page.undone', $this->review()->undo($this->user(), self::workspace(), array_intersect_key($this->viewed['changes'][0] ?? [], [$product => true])));
    }

    public function undoAllAction(): Action
    {
        return Action::make('undoAll')
            ->label(__('categories_page.undo_all'))
            ->color('gray')
            ->requiresConfirmation()
            ->action(fn () => $this->report('categories_page.undone', $this->review()->undo($this->user(), self::workspace(), $this->viewed['changes'][0] ?? [])));
    }

    // Readers used by the view are protected: Livewire lets the browser call any public method and returns its result.

    /** @return array<string, mixed> see CategoryReview::read() */
    protected function state(): array
    {
        return $this->read['state'] ??= $this->review()->read(self::workspace());
    }

    /** @return list<array{id: int, sku: string, name: string, before: int|null, after: int, version: int}> */
    protected function changes(): array
    {
        return $this->read['changes'] ??= $this->review()->changes(self::workspace());
    }

    protected function waiting(): int
    {
        return array_sum(array_map(static fn (array $group): int => count($group['products']), $this->state()['proposals']));
    }

    /** @return array<int, string> */
    protected function categories(): array
    {
        return $this->read['categories'] ??= app(ProductCategoryTreeOptions::class)->selectableOptions((string) self::workspace()->id);
    }

    protected function categoryName(?int $id): string
    {
        return $id === null ? __('categories_page.none')
            : (($this->read['names'] ??= app(ProductCategoryTreeOptions::class)->options((string) self::workspace()->id))[$id] ?? '');
    }

    private function chosen(string $key): ?int
    {
        $category = $this->answers[$key] ?? null;
        if (! is_numeric($category) || ! array_key_exists((int) $category, $this->categories())) {
            Notification::make()->warning()->title(__('categories_page.choose'))->send();

            return null;
        }

        return (int) $category;
    }

    /** @param list<string> $groups of proposals */
    private function accept(array $groups, ?int $onlyProduct = null): void
    {
        $viewed = $seen = [];
        foreach ($groups as $key) {
            $versions = $this->viewed['proposals'][$key];
            $versions = $onlyProduct === null ? $versions : array_intersect_key($versions, [$onlyProduct => true]);
            $viewed += array_map(static fn (int $version): array => ['to' => (int) Str::after((string) $key, '-'), 'version' => $version], $versions);
            $seen = [...$seen, ...array_slice(array_keys($versions), 0, self::SHOWN)];
        }
        $this->report('categories_page.accepted', $this->review()->accept($this->user(), self::workspace(), $viewed, $seen));
    }

    private function choose(int $product, ?int $category, string $message): void
    {
        $version = array_find([...array_values($this->viewed['proposals'] ?? []), ...array_values($this->viewed['questions'] ?? [])], static fn (array $versions): bool => isset($versions[$product]))[$product] ?? null;
        abort_if($version === null, 404);
        $this->decide(function () use ($product, $category, $version, $message): void {
            $this->review()->choose($this->user(), self::workspace(), $product, $category, $version);
            $this->done($message);
        });
    }

    /** Says why a decision was not taken instead of a silent field error: the page has no form. */
    private function decide(\Closure $decision): void
    {
        try {
            $decision();
        } catch (ValidationException $refused) {
            $this->done($refused->getMessage(), isGood: false);
        }
    }

    /** @param array{changed: list<int>, stale: int} $result */
    private function report(string $message, array $result): void
    {
        $this->done(__($message, ['count' => count($result['changed'])]), isGood: $result['stale'] === 0,
            more: $result['stale'] === 0 ? null : __('categories_page.stale', ['count' => $result['stale']]));
    }

    private function done(string $message, bool $isGood = true, ?string $more = null): void
    {
        $this->read = [];
        Notification::make()->status($isGood ? 'success' : 'warning')->title($message)->body($more)->send();
    }

    private function review(): CategoryReview
    {
        return app(CategoryReview::class);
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
