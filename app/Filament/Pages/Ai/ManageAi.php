<?php

namespace App\Filament\Pages\Ai;

use App\Enums\AiFailure;
use App\Models\AiConnection;
use App\Models\AiModel;
use App\Models\AiUsageEntry;
use App\Models\AiWorkspaceSettings;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiBudgetGuard;
use App\Services\Ai\AiCall;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiConnectionService;
use App\Services\Ai\AiGateway;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Contracts\Support\Htmlable;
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
    public string $tab = 'connections';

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

        return $user instanceof User && app(AiConnectionService::class)->canManage($user, self::workspace());
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [$this->settingsAction(), $this->connectAction()];
    }

    public function settingsAction(): Action
    {
        return Action::make('settings')
            ->label(__('ai.actions.settings'))
            ->modalSubmitActionLabel(__('ai.actions.save'))
            ->color('gray')
            ->modalWidth('md')
            ->fillForm(fn (): array => [
                'is_enabled' => (bool) $this->settings()?->is_enabled,
                'budget_total_usd' => $this->settings()?->budget_total_usd,
            ])
            ->schema([
                Toggle::make('is_enabled')->label(__('ai.fields.enabled'))->helperText(__('ai.hints.enabled')),
                TextInput::make('budget_total_usd')
                    ->label(__('ai.fields.budget'))
                    ->helperText(__('ai.hints.budget'))
                    ->prefix('$')
                    ->rules(['nullable', 'decimal:0,4', 'min:0', 'max:100000'])
                    ->requiredIfAccepted('is_enabled'),
            ])
            ->action(function (array $data): void {
                $this->service()->updateWorkspace(
                    $this->user(),
                    self::workspace(),
                    (bool) $data['is_enabled'],
                    filled($data['budget_total_usd']) ? (string) $data['budget_total_usd'] : null,
                );
                $this->notifySaved();
            });
    }

    public function connectAction(): Action
    {
        return Action::make('connect')
            ->label(__('ai.actions.connect'))
            ->modalWidth('md')
            ->modalSubmitActionLabel(__('ai.actions.check_and_save'))
            ->schema([
                Select::make('driver')
                    ->label(__('ai.fields.provider'))
                    ->options(array_map(static fn (array $driver): string => $driver['label'], config('ai_gateway.drivers')))
                    ->required(),
                TextInput::make('label')
                    ->label(__('ai.fields.label'))
                    ->required()
                    ->maxLength(120)
                    ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                        if (AiConnection::query()->where('label', $value)->exists()) {
                            $fail(__('ai.errors.label_taken'));
                        }
                    }),
                $this->keyInput(),
            ])
            ->action(function (array $data): void {
                $this->attempt(fn () => $this->service()->connect(
                    $this->user(),
                    self::workspace(),
                    $data['driver'],
                    $data['label'],
                    $data['api_key'],
                ), __('ai.notifications.connected'), keepOpen: true);
            });
    }

    public function replaceKeyAction(): Action
    {
        return Action::make('replaceKey')
            ->label(__('ai.actions.replace_key'))
            ->link()
            ->modalWidth('md')
            ->modalSubmitActionLabel(__('ai.actions.check_and_save'))
            ->schema([$this->keyInput()])
            ->action(function (array $data, array $arguments): void {
                $this->attempt(fn () => $this->service()->replaceKey(
                    $this->user(),
                    self::workspace(),
                    $arguments['connection'],
                    $data['api_key'],
                ), __('ai.notifications.key_replaced'), keepOpen: true);
            });
    }

    public function configureModelAction(): Action
    {
        return Action::make('configureModel')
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
                    self::workspace(),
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
            ->label(__('ai.actions.add_model'))
            ->modalSubmitActionLabel(__('ai.actions.save'))
            ->link()
            ->modalWidth('md')
            ->schema([
                TextInput::make('model_id')->label(__('ai.fields.model_id'))->required()->maxLength(160)
                    ->regex('/^[A-Za-z0-9][A-Za-z0-9._:\-]*$/'),
            ])
            ->action(function (array $data, array $arguments): void {
                $this->service()->addModel($this->user(), self::workspace(), $arguments['connection'], $data['model_id']);
                $this->showAllModels = true;
                $this->notifySaved();
            });
    }

    public function testModelAction(): Action
    {
        return Action::make('testModel')
            ->label(__('ai.actions.test_model'))
            ->link()
            ->requiresConfirmation()
            ->modalDescription(__('ai.hints.test_model'))
            ->action(function (array $arguments): void {
                abort_unless(self::canAccess(), 403);
                $this->attempt(function () use ($arguments): string {
                    $result = app(AiGateway::class)->run(new AiCall(
                        model: $this->model($arguments),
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
            fn () => $this->service()->check($this->user(), self::workspace(), $connectionId),
            __('ai.notifications.check_ok'),
        );
    }

    public function toggleConnection(string $connectionId, bool $enabled): void
    {
        $this->service()->setConnectionEnabled($this->user(), self::workspace(), $connectionId, $enabled);
        $this->notifySaved();
    }

    public function settings(): ?AiWorkspaceSettings
    {
        return AiWorkspaceSettings::query()->first();
    }

    public function spent(): string
    {
        return app(AiBudgetGuard::class)->spent((string) self::workspace()->id);
    }

    /** @return Collection<int, AiConnection> */
    public function connections(): Collection
    {
        return AiConnection::query()->orderBy('label')->get();
    }

    /** @return Collection<int, AiModel> */
    public function modelsOf(AiConnection $connection): Collection
    {
        return $connection->models()->orderByDesc('is_enabled')->orderBy('display_name')->get()
            ->filter(fn (AiModel $model): bool => $this->showAllModels
                || $model->is_enabled
                || $model->hasPrice()
                || AiConnectionService::priceHint($model->model_id) !== null)
            ->values();
    }

    /** @return Collection<int, AiUsageEntry> */
    public function usage(): Collection
    {
        return AiUsageEntry::query()->latest()->limit(20)->get();
    }

    public function checkStatus(AiConnection $connection): string
    {
        return match (true) {
            $connection->last_check_status === null => __('ai.status.unchecked'),
            $connection->last_check_status === AiConnection::CHECK_OK => __('ai.status.ok'),
            default => AiFailure::tryFrom($connection->last_check_status)?->message() ?? $connection->last_check_status,
        };
    }

    private function keyInput(): TextInput
    {
        return TextInput::make('api_key')
            ->label(__('ai.fields.api_key'))
            ->helperText(__('ai.hints.api_key'))
            ->password()
            ->autocomplete('new-password')
            ->required()
            ->maxLength(500);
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
        return $this->service()->model(self::workspace(), (string) $arguments['model']);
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
