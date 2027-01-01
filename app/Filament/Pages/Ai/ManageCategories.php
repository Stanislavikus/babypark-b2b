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
use Livewire\Attributes\Url;

/** Which category a product belongs to: proposals to accept, one question for each cause, changes to take back. */
class ManageCategories extends Page
{
    protected const TABS = ['proposals', 'questions', 'changes'];

    protected const SHOWN = 100;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'ai/categories';

    protected string $view = 'filament.pages.ai.manage-categories';

    #[Url]
    public string $tab = 'proposals';

    /** @var array<string, mixed> question or product => category chosen on the screen */
    public array $answers = [];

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
                ->action(fn () => $this->accepted($this->review()->accept($this->user(), self::workspace()))),
        ];
    }

    public function acceptGroup(string $key): void
    {
        $group = $this->state()['proposals'][$key] ?? null;
        abort_if($group === null, 404);
        $this->accepted($this->review()->accept($this->user(), self::workspace(), array_column($group['products'], 'id')));
    }

    public function acceptOne(int $product): void
    {
        $this->accepted($this->review()->accept($this->user(), self::workspace(), [$product]));
    }

    /** The name speaks for another category, but a person knows better. */
    public function keep(int $product): void
    {
        $this->review()->choose($this->user(), self::workspace(), $product, null);
        $this->done(__('categories_page.kept'));
    }

    public function answer(string $key): void
    {
        $question = $this->state()['questions'][$key] ?? null;
        abort_if($question === null, 404);
        $category = $this->chosen($key);
        if ($category === null) {
            return;
        }
        match ($question['cause']) {
            'type' => $this->review()->answerType($this->user(), self::workspace(), $question['key'], $category),
            'brand' => $this->review()->answerBrand($this->user(), self::workspace(), $question['key'], $category),
            default => $this->review()->choose($this->user(), self::workspace(), (int) $question['key'], $category),
        };
        // The answer is a decision about these products already, there is nothing left to accept.
        $this->review()->accept($this->user(), self::workspace(), array_column($question['products'], 'id'));
        $this->done(__('categories_page.answered', ['count' => count($question['products'])]));
    }

    public function answerProduct(int $product): void
    {
        $category = $this->chosen('product-'.$product);
        if ($category !== null) {
            $this->review()->choose($this->user(), self::workspace(), $product, $category);
            $this->done(__('categories_page.answered', ['count' => 1]));
        }
    }

    public function undo(int $product): void
    {
        $count = $this->review()->undo($this->user(), self::workspace(), [$product]);
        $this->done(__('categories_page.undone', ['count' => $count]));
    }

    public function undoAllAction(): Action
    {
        return Action::make('undoAll')
            ->label(__('categories_page.undo_all'))
            ->color('gray')
            ->requiresConfirmation()
            ->action(function (): void {
                $count = $this->review()->undo($this->user(), self::workspace(), array_column($this->changes(), 'id'));
                $this->done(__('categories_page.undone', ['count' => $count]));
            });
    }

    // Readers used by the view are protected: Livewire lets the browser call any public method and returns its result.

    /** @return array<string, mixed> see CategoryReview::read() */
    protected function state(): array
    {
        return $this->read['state'] ??= $this->review()->read(self::workspace());
    }

    /** @return list<array{id: int, sku: string, name: string, before: int|null, after: int}> */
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

    /** @param list<int> $ids */
    private function accepted(array $ids): void
    {
        $this->done(__('categories_page.accepted', ['count' => count($ids)]));
    }

    private function done(string $message): void
    {
        $this->read = [];
        Notification::make()->success()->title($message)->send();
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
