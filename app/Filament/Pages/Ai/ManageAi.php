<?php

namespace App\Filament\Pages\Ai;

use App\Enums\AiFailure;
use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\AiPlatformSettings;
use App\Models\AiUsageEntry;
use App\Models\AiWorkspaceSettings;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiBudgetGuard;
use App\Services\Ai\AiCall;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiConnectionService;
use App\Services\Ai\AiGateway;
use App\Services\Ai\DataServiceCheck;
use App\Support\Platform\PlatformAdminAuthorization;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

class ManageAi extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-sparkles';

    protected static string|\UnitEnum|null $navigationGroup = 'Налаштування';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'ai';

    protected string $view = 'filament.pages.ai.manage-ai';

    #[Url]
    public string $tab = 'processes';

    /** Provider lists are long; by default only models already in use or with a known price are shown. */
    public bool $showAllModels = false;

    public static function getNavigationLabel(): string
    {
        return __('ai.page.title');
    }

    public function getTitle(): string|Htmlable
    {
        return __('ai.page.title');
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && (PlatformAdminAuthorization::canManage($user) || app(AiConnectionService::class)->canManage($user, self::workspace()));
    }

    // Readers used by the view are protected: Livewire lets the browser call any public method and returns its result.

    protected function isPlatformOwner(): bool
    {
        return PlatformAdminAuthorization::canManage($this->user());
    }

    protected function managesWorkspace(): bool
    {
        return $this->service()->canManage($this->user(), self::workspace());
    }

    /** @return list<string> */
    protected function tabs(): array
    {
        return $this->isPlatformOwner() ? ['processes', 'connections', 'workspaces', 'usage'] : ['processes', 'connections', 'usage'];
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [$this->platformSettingsAction(), $this->settingsAction(), $this->connectAction()];
    }

    public function platformSettingsAction(): Action
    {
        return Action::make('platformSettings')
            ->label(__('ai.actions.platform_settings'))
            ->visible(fn (): bool => $this->isPlatformOwner())
            ->modalSubmitActionLabel(__('ai.actions.save'))
            ->color('gray')
            ->modalWidth('md')
            ->fillForm(fn (): array => $this->platform()->only(['is_enabled', 'budget_total_usd']))
            ->schema([
                Toggle::make('is_enabled')->label(__('ai.fields.platform_enabled'))->helperText(__('ai.hints.platform_enabled')),
                $this->moneyInput('budget_total_usd')
                    ->label(__('ai.fields.platform_budget'))
                    ->helperText(__('ai.hints.platform_budget'))
                    ->requiredIfAccepted('is_enabled'),
            ])
            ->action(function (array $data): void {
                $this->service()->updatePlatform($this->user(), (bool) $data['is_enabled'], self::money($data['budget_total_usd']));
                $this->notifySaved();
            });
    }

    public function workspaceLimitAction(): Action
    {
        return Action::make('workspaceLimit')
            ->visible(fn (): bool => $this->isPlatformOwner())
            ->label(__('ai.actions.workspace_limit'))
            ->link()
            ->modalWidth('md')
            ->modalHeading(fn (array $arguments): string => Workspace::query()->findOrFail($arguments['workspace'])->name)
            ->modalSubmitActionLabel(__('ai.actions.save'))
            ->fillForm(fn (array $arguments): array => [
                'platform_limit_usd' => AiWorkspaceSettings::withoutWorkspaceScope()
                    ->where('workspace_id', $arguments['workspace'])
                    ->value('platform_limit_usd'),
            ])
            ->schema([
                $this->moneyInput('platform_limit_usd')
                    ->label(__('ai.fields.workspace_limit'))
                    ->helperText(__('ai.hints.workspace_limit')),
            ])
            ->action(function (array $data, array $arguments): void {
                $this->service()->setWorkspaceLimit(
                    $this->user(),
                    Workspace::query()->findOrFail($arguments['workspace']),
                    self::money($data['platform_limit_usd']),
                );
                $this->notifySaved();
            });
    }

    public function settingsAction(): Action
    {
        return Action::make('settings')
            ->label(__('ai.actions.settings'))
            ->visible(fn (): bool => $this->managesWorkspace())
            ->modalSubmitActionLabel(__('ai.actions.save'))
            ->color('gray')
            ->modalWidth('md')
            ->fillForm(fn (): array => [
                'is_enabled' => (bool) $this->settings()?->is_enabled,
                'budget_total_usd' => $this->settings()?->budget_total_usd,
            ])
            ->schema([
                Toggle::make('is_enabled')->label(__('ai.fields.enabled'))->helperText(__('ai.hints.enabled')),
                $this->moneyInput('budget_total_usd')
                    ->label(__('ai.fields.budget'))
                    ->helperText(__('ai.hints.budget')),
            ])
            ->action(function (array $data): void {
                $this->service()->updateWorkspace(
                    $this->user(),
                    self::workspace(),
                    (bool) $data['is_enabled'],
                    self::money($data['budget_total_usd']),
                );
                $this->notifySaved();
            });
    }

    public function connectAction(): Action
    {
        return Action::make('connect')
            ->label(__('ai.actions.connect'))
            ->visible(fn (): bool => $this->isPlatformOwner())
            ->modalWidth('md')
            ->modalSubmitActionLabel(__('ai.actions.check_and_save'))
            ->schema([
                Select::make('driver')
                    ->label(__('ai.fields.provider'))
                    ->options(array_map(static fn (array $driver): string => $driver['label'], config('ai_gateway.drivers')))
                    ->live()
                    ->required(),
                TextInput::make('label')
                    ->label(__('ai.fields.label'))
                    ->required()
                    ->maxLength(120)
                    ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                        if (AiConnection::ownedByPlatform()->where('label', $value)->exists()) {
                            $fail(__('ai.errors.label_taken'));
                        }
                    }),
                ...$this->credentialInputs(static fn (Get $get): ?string => $get('driver')),
            ])
            ->action(function (array $data): void {
                $this->attempt(fn () => $this->service()->connect(
                    $this->user(),
                    $data['driver'],
                    $data['label'],
                    self::credentials($data['driver'], $data),
                ), $this->savedMessage($data['driver'], 'connected'), keepOpen: true);
            });
    }

    public function replaceKeyAction(): Action
    {
        return Action::make('replaceKey')
            ->visible(fn (): bool => $this->isPlatformOwner())
            ->label(__('ai.actions.replace_key'))
            ->link()
            ->modalWidth('md')
            ->modalSubmitActionLabel(__('ai.actions.check_and_save'))
            ->schema(fn (array $arguments): array => $this->credentialInputs(fn (): string => $this->connection($arguments)->driver))
            ->action(function (array $data, array $arguments): void {
                $connection = $this->connection($arguments);
                $this->attempt(fn () => $this->service()->replaceCredentials(
                    $this->user(),
                    $connection->id,
                    self::credentials($connection->driver, $data),
                ), $this->savedMessage($connection->driver, 'key_replaced'), keepOpen: true);
            });
    }

    public function configureModelAction(): Action
    {
        return Action::make('configureModel')
            ->visible(fn (): bool => $this->isPlatformOwner())
            ->label(__('ai.actions.configure_model'))
            ->modalSubmitActionLabel(__('ai.actions.save'))
            ->link()
            ->modalWidth('md')
            ->modalHeading(fn (array $arguments): string => $this->model($arguments)->display_name)
            ->fillForm(function (array $arguments): array {
                $model = $this->model($arguments);
                $hint = AiConnectionService::priceHint($model->model_id);

                return [
                    'input_price' => $model->input_price_per_mtok ?? $hint[0] ?? null,
                    'output_price' => $model->output_price_per_mtok ?? $hint[1] ?? null,
                    'is_enabled' => $model->is_enabled,
                ];
            })
            ->schema([
                TextInput::make('input_price')->label(__('ai.fields.input_price'))->prefix('$')
                    ->required()->rules(['decimal:0,6', 'gt:0', 'max:10000']),
                TextInput::make('output_price')->label(__('ai.fields.output_price'))->prefix('$')
                    ->helperText(__('ai.hints.price'))
                    ->required()->rules(['decimal:0,6', 'gt:0', 'max:10000']),
                Toggle::make('is_enabled')->label(__('ai.fields.model_enabled')),
            ])
            ->action(function (array $data, array $arguments): void {
                $this->service()->configureModel(
                    $this->user(),
                    $arguments['model'],
                    (string) $data['input_price'],
                    (string) $data['output_price'],
                    (bool) $data['is_enabled'],
                );
                $this->notifySaved();
            });
    }

    public function addModelAction(): Action
    {
        return Action::make('addModel')
            ->visible(fn (): bool => $this->isPlatformOwner())
            ->label(__('ai.actions.add_model'))
            ->modalSubmitActionLabel(__('ai.actions.save'))
            ->link()
            ->modalWidth('md')
            ->schema([
                TextInput::make('model_id')->label(__('ai.fields.model_id'))->required()->maxLength(160)
                    ->regex('/^[A-Za-z0-9][A-Za-z0-9._:\-]*$/'),
            ])
            ->action(function (array $data, array $arguments): void {
                $this->service()->addModel($this->user(), $arguments['connection'], $data['model_id']);
                $this->showAllModels = true;
                $this->notifySaved();
            });
    }

    public function testModelAction(): Action
    {
        return Action::make('testModel')
            ->visible(fn (): bool => $this->isPlatformOwner())
            ->label(__('ai.actions.test_model'))
            ->link()
            ->requiresConfirmation()
            ->modalDescription(__('ai.hints.test_model'))
            ->action(function (array $arguments): void {
                $this->attempt(function () use ($arguments): string {
                    $result = app(AiGateway::class)->run(new AiCall(
                        model: $this->model($arguments),
                        workspaceId: (string) self::workspace()->id,
                        task: 'connection_check',
                        instructions: 'Reply with one short greeting in Ukrainian.',
                        prompt: 'Greeting',
                        schema: static fn (JsonSchema $schema): array => ['value' => $schema->string()->required()],
                        maxOutputTokens: 1_000,
                    ));

                    return __('ai.notifications.test_ok', [
                        'text' => mb_substr((string) ($result->data['value'] ?? ''), 0, 120),
                        'cost' => $result->costUsd,
                    ]);
                });
            });
    }

    public function check(string $connectionId): void
    {
        $this->attempt(
            fn () => $this->service()->check($this->user(), $connectionId),
            __('ai.notifications.check_ok'),
        );
    }

    public function toggleConnection(string $connectionId, bool $enabled): void
    {
        $this->service()->setConnectionEnabled($this->user(), $connectionId, $enabled);
        $this->notifySaved();
    }

    protected function settings(): ?AiWorkspaceSettings
    {
        return AiWorkspaceSettings::query()->first();
    }

    protected function platform(): AiPlatformSettings
    {
        return AiPlatformSettings::current();
    }

    protected function spentOnPlatform(?string $workspaceId = null): string
    {
        return app(AiBudgetGuard::class)->spentOnPlatform($workspaceId);
    }

    /** What the current workspace may still not do, if anything stops it before the first request. */
    protected function blockedBy(): ?AiFailure
    {
        $platform = $this->platform();
        $settings = $this->settings();

        return match (true) {
            ! $platform->is_enabled => AiFailure::PlatformDisabled,
            $platform->budget_total_usd === null, $settings?->platform_limit_usd === null => AiFailure::PlatformLimitNotSet,
            ! $settings->is_enabled => AiFailure::WorkspaceDisabled,
            default => null,
        };
    }

    /**
     * Amounts only: the platform owner does not see products or texts of the workspaces here.
     *
     * @return Collection<int, array{id: string, name: string, enabled: bool, limit: ?string, spent: string}>
     */
    protected function workspaces(): Collection
    {
        abort_unless($this->isPlatformOwner(), 403);
        $settings = AiWorkspaceSettings::withoutWorkspaceScope()->get()->keyBy('workspace_id');

        return Workspace::query()->orderBy('name')->get()->map(fn (Workspace $workspace): array => [
            'id' => (string) $workspace->id,
            'name' => $workspace->name,
            'enabled' => (bool) $settings->get($workspace->id)?->is_enabled,
            'limit' => $settings->get($workspace->id)?->platform_limit_usd,
            'spent' => $this->spentOnPlatform((string) $workspace->id),
        ]);
    }

    /**
     * The path of a product from its data to a finished text. Only steps with a page work.
     *
     * @return array<string, class-string<Page>|null>
     */
    protected function processes(): array
    {
        return [
            'data' => null, 'name' => ManageNames::class, 'category' => ManageCategories::class, 'specs' => ManageCharacteristics::class, 'keywords' => ManageKeywords::class,
            'questions' => ManageQuestions::class, 'reviews' => ManageReviews::class, 'content' => null, 'facts' => null,
        ];
    }

    /** @return Collection<int, AiConnection> */
    protected function connections(): Collection
    {
        return AiConnection::ownedByPlatform()->orderBy('label')->get();
    }

    /** @return Collection<int, AiModel> */
    protected function modelsOf(AiConnection $connection): Collection
    {
        return $connection->models()->orderByDesc('is_enabled')->orderBy('display_name')->get()
            ->filter(fn (AiModel $model): bool => $this->showAllModels
                || $model->is_enabled
                || $model->hasPrice()
                || AiConnectionService::priceHint($model->model_id) !== null)
            ->values();
    }

    /** @return Collection<int, AiUsageEntry> */
    protected function usage(): Collection
    {
        return AiUsageEntry::query()->latest()->limit(20)->get();
    }

    protected function canCheck(AiConnection $connection): bool
    {
        return $connection->providesModels() || DataServiceCheck::isAvailable($connection->driver);
    }

    /** @return array{id: string, name: string} */
    protected function currentWorkspace(): array
    {
        return ['id' => (string) self::workspace()->id, 'name' => self::workspace()->name];
    }

    protected function checkStatus(AiConnection $connection): string
    {
        return match (true) {
            $connection->last_check_status === null => __('ai.status.unchecked'),
            $connection->balance_usd !== null && bccomp((string) $connection->balance_usd, '0', 4) <= 0 => AiFailure::NoCredits->message(),
            $connection->last_check_status === AiConnection::CHECK_OK => __('ai.status.ok'),
            default => AiFailure::tryFrom($connection->last_check_status)?->message() ?? $connection->last_check_status,
        };
    }

    /**
     * @param  \Closure  $driver  resolves the chosen or stored driver
     * @return list<TextInput>
     */
    private function credentialInputs(\Closure $driver): array
    {
        return array_map(
            fn (string $field): TextInput => TextInput::make($field)
                ->label(__('ai.fields.'.$field))
                ->visible(fn (TextInput $component): bool => in_array(
                    $field,
                    AiConnection::credentialFields($component->evaluate($driver)),
                    true,
                ))
                ->helperText($field === 'login' ? null : __('ai.hints.api_key'))
                ->password($field !== 'login')
                ->autocomplete($field === 'login' ? 'off' : 'new-password')
                ->required()
                ->maxLength(500),
            ['api_key', 'login', 'password'],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private static function credentials(string $driver, array $data): array
    {
        return array_map(strval(...), Arr::only($data, AiConnection::credentialFields($driver)));
    }

    /** Never claims a check that the service does not offer. */
    private function savedMessage(string $driver, string $message): string
    {
        return match (true) {
            config("ai_gateway.drivers.{$driver}.kind") === 'model' => __('ai.notifications.'.$message),
            DataServiceCheck::isAvailable($driver) => __('ai.notifications.data_checked'),
            default => __('ai.notifications.data_unchecked'),
        };
    }

    private function moneyInput(string $name): TextInput
    {
        return TextInput::make($name)->prefix('$')->rules(['nullable', 'decimal:0,4', 'min:0', 'max:100000']);
    }

    private static function money(mixed $value): ?string
    {
        return filled($value) ? (string) $value : null;
    }

    /** Runs a provider action; a returned string replaces the default success text. */
    private function attempt(\Closure $action, string $success = '', bool $keepOpen = false): void
    {
        try {
            $result = $action();
        } catch (AiCallFailed $failure) {
            Notification::make()->title($failure->reason->message())->danger()->persistent()->send();

            if ($keepOpen) {
                throw new Halt;
            }

            return;
        }

        Notification::make()->title(is_string($result) ? $result : $success)->success()->send();
    }

    private function notifySaved(): void
    {
        Notification::make()->title(__('ai.notifications.saved'))->success()->send();
    }

    /** @param array<string, mixed> $arguments */
    private function model(array $arguments): AiModel
    {
        return $this->service()->model($this->user(), (string) $arguments['model']);
    }

    /** @param array<string, mixed> $arguments */
    private function connection(array $arguments): AiConnection
    {
        return $this->connections()->findOrFail((string) $arguments['connection']);
    }

    private function service(): AiConnectionService
    {
        return app(AiConnectionService::class);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private static function workspace(): Workspace
    {
        return app(WorkspaceContext::class)->current();
    }
}
