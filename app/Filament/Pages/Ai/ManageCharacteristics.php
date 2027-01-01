<?php

namespace App\Filament\Pages\Ai;

use App\Jobs\Ai\ResearchCharacteristicsJob;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiBudgetGuard;
use App\Services\Ai\AiModelChoice;
use App\Services\Ai\Attributes\AttributeResearch;
use App\Services\Ai\Attributes\CharacteristicRegister;
use App\Services\Ai\Attributes\MissingCharacteristicsFile;
use App\Services\Ai\Attributes\ResearchMemory;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Characteristics of products: what is filled, what was found with its sources, one question for each characteristic. */
class ManageCharacteristics extends Page
{
    protected const TABS = ['products', 'proposals', 'questions', 'changes'];

    protected const SHOWN = 200;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'ai/characteristics';

    protected string $view = 'filament.pages.ai.manage-characteristics';

    #[Url]
    public string $tab = 'products';

    /** @var array<string, mixed> product and field => value chosen on the screen */
    public array $answers = [];

    /** @var array<string, mixed>|null what was read in this request */
    private ?array $read = null;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && ManageAi::canAccess()
            && app(WorkspaceAuthorization::class)->allows($user, self::workspace(), WorkspacePermissions::MANAGE_PRODUCTS);
    }

    public function getTitle(): string|Htmlable
    {
        return __('characteristics_page.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('characteristics_page.subtitle');
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [ManageAi::getUrl() => __('ai.page.title'), __('characteristics_page.title')];
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('writeAll')
                ->label(fn (): string => __('characteristics_page.write_all', ['count' => count($this->state()['proposals'])]))
                ->requiresConfirmation()
                ->modalDescription(__('characteristics_page.write_all_hint'))
                ->visible(fn (): bool => $this->state()['proposals'] !== [])
                ->action(fn () => $this->done(__('characteristics_page.written', ['count' => $this->register()->write($this->user(), self::workspace())]))),
            Action::make('missingFile')
                ->label(__('characteristics_page.file.button'))
                ->color('gray')
                ->visible(fn (): bool => MissingCharacteristicsFile::types($this->state()['products']) !== [])
                ->modalDescription(__('characteristics_page.file.hint'))
                ->schema([
                    Select::make('type')->label(__('characteristics_page.file.type'))->required()->selectablePlaceholder(false)->live()
                        ->options(fn (): array => array_map(static fn (array $type): string => $type['label'].' ('.$type['products'].')', MissingCharacteristicsFile::types($this->state()['products'])))
                        ->default(fn (): ?string => array_key_first(MissingCharacteristicsFile::types($this->state()['products']))),
                    Select::make('brand')->label(__('characteristics_page.file.brand'))->placeholder(__('characteristics_page.file.all_brands'))->searchable()
                        ->helperText(__('characteristics_page.file.brand_hint'))
                        ->options(function (Get $get): array {
                            $brands = MissingCharacteristicsFile::brands($this->state()['products'], (string) $get('type'));

                            return array_combine($brands, $brands);
                        }),
                ])
                ->action(function (array $data): BinaryFileResponse {
                    $path = (string) tempnam(sys_get_temp_dir(), 'missing');
                    MissingCharacteristicsFile::write(MissingCharacteristicsFile::rows($this->state()['products'], (string) $data['type'], filled($data['brand'] ?? null) ? (string) $data['brand'] : null), $path);

                    return response()->download($path, __('characteristics_page.file.filename').'-'.now()->format('Y-m-d').'.xlsx')->deleteFileAfterSend();
                }),
            Action::make('search')
                ->label(fn (): string => __('characteristics_page.search', ['count' => count($this->toSearch())]))
                ->color('gray')
                ->visible(fn (): bool => $this->toSearch() !== [] && $this->highestCost() !== null)
                ->modalDescription(fn (): string => __('characteristics_page.search_hint', ['cost' => $this->highestCost()]))
                ->schema([
                    TextInput::make('limit')->label(__('characteristics_page.limit'))->numeric()->required()->minValue(0.01)->prefix('$'),
                ])
                ->action(function (array $data): void {
                    $limit = bcadd((string) $data['limit'], '0', 6);
                    $spent = app(AiBudgetGuard::class)->spentOnTask((string) self::workspace()->id, AttributeResearch::TASK);
                    ResearchCharacteristicsJob::dispatch((string) self::workspace()->id, array_keys($this->toSearch()), bcadd($spent, $limit, 6));
                    $this->done(__('characteristics_page.search_started'));
                }),
        ];
    }

    public function write(string $row): void
    {
        $this->done(__('characteristics_page.written', ['count' => $this->register()->write($this->user(), self::workspace(), [$row])]));
    }

    /** @param  ?string  $offered  the value of the button beside the field, taken in one click */
    public function decide(int $product, string $code, ?string $offered = null): void
    {
        $value = $offered ?? $this->answers[$product.'-'.$code] ?? null;
        if (! is_scalar($value) || trim((string) $value) === '') {
            Notification::make()->warning()->title(__('characteristics_page.choose'))->send();

            return;
        }
        $this->register()->decide($this->user(), self::workspace(), $product, $code, (string) $value);
        unset($this->answers[$product.'-'.$code]);
        $this->done(__('characteristics_page.decided'));
    }

    public function exempt(int $product, string $code, bool $forType = false): void
    {
        $this->done(__('characteristics_page.exempted', ['count' => $this->register()->exempt($this->user(), self::workspace(), $product, $code, $forType)]));
    }

    public function undo(string $row): void
    {
        $this->done(__($this->register()->undo($this->user(), self::workspace(), $row) ? 'characteristics_page.undone' : 'characteristics_page.changed_meanwhile'));
    }

    // Readers used by the view are protected: Livewire lets the browser call any public method and returns its result.

    /** @return array<string, mixed> see CharacteristicRegister::read() */
    protected function state(): array
    {
        return $this->read ??= $this->register()->read(self::workspace());
    }

    /** @return array<int, int> products nobody has searched for yet => number of characteristics */
    private function toSearch(): array
    {
        $products = array_filter($this->state()['products'], static fn (array $product): bool => ! $product['is_empty'] && ! $product['is_searched'] && ! $product['is_ready']);

        return array_combine(array_column($products, 'id'), array_map(static fn (array $product): int => $product['required'] + $product['other'], $products));
    }

    private function highestCost(): ?string
    {
        $models = AiModelChoice::independent(self::workspace(), 2);
        if ($models === [] || ResearchMemory::searchConnection(self::workspace()) === null) {
            return null;
        }
        $sum = array_reduce($this->toSearch(), static fn (string $sum, int $fields): string => bcadd($sum, AttributeResearch::highestCost($models[0], $models[1] ?? $models[0], $fields), 6), '0');

        return '$'.number_format((float) $sum, 2, ',', ' ');
    }

    private function done(string $message): void
    {
        $this->read = null;
        Notification::make()->success()->title($message)->send();
    }

    private function register(): CharacteristicRegister
    {
        return app(CharacteristicRegister::class);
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
