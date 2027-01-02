<?php

namespace App\Filament\Pages\Sources;

use App\Filament\Pages\Sources\Concerns\InteractsWithOdooSourceHealth;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\OdooStatusHold;
use App\Models\User;
use App\Services\Sources\Odoo\OdooAutoIntakeService;
use App\Services\Sources\Odoo\OdooAutoIntakeSettings;
use App\Services\Sources\Odoo\OdooConnectionSetupService;
use App\Services\Sources\Odoo\OdooConnectorAccess;
use App\Services\Sources\Odoo\OdooDataSourceLocator;
use App\Services\Sources\Odoo\OdooSourceSettings;
use App\Services\Sources\Odoo\OdooWriterConnectionSetupService;
use App\Services\Sources\Odoo\OdooWriteSourceSettings;
use App\Services\Sources\Odoo\Write\OdooNameAutoReturn;
use App\Services\Sources\Odoo\Write\OdooStatusRecheck;
use App\Services\Sources\Odoo\Write\OdooWriteBackAdobeResolver;
use App\Support\Connectors\ConnectorAuthorization;
use App\Support\Sources\Odoo\OdooConnectionCheckMessages;
use App\Support\Sources\Odoo\OdooUiExceptionMapper;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ManageOdooDataSource extends Page implements HasForms
{
    use InteractsWithForms;
    use InteractsWithOdooSourceHealth;

    private const int SHOWN = 20;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cloud';

    protected static ?string $navigationLabel = null;

    protected static ?string $slug = 'data-sources/odoo';

    protected string $view = 'filament.pages.sources.manage-odoo-data-source';

    #[Locked]
    public ?string $dataSourceId = null;

    public ?array $data = [];

    public ?string $checkMessage = null;

    public bool $replacingKey = false;

    public ?string $replacementKey = null;

    public ?string $writeCheckMessage = null;

    public static function getNavigationGroup(): ?string
    {
        return __('odoo.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('odoo.navigation.connection');
    }

    public function getTitle(): string|Htmlable
    {
        return __('odoo.connection.page_title');
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && app(ConnectorAuthorization::class)->canManage($user, app(WorkspaceContext::class)->current());
    }

    public function mount(OdooDataSourceLocator $locator): void
    {
        $workspace = app(WorkspaceContext::class)->current();
        $source = $locator->forWorkspace($workspace);

        if ($source !== null) {
            $this->dataSourceId = (string) $source->id;
            $settings = OdooSourceSettings::from($source);
            $account = ConnectorAccount::withoutWorkspaceScope()->find($settings->connectorAccountId);

            $writeSettings = OdooWriteSourceSettings::from($source);
            $writer = $writeSettings->writeConnectorAccountId !== null
                ? ConnectorAccount::withoutWorkspaceScope()->find($writeSettings->writeConnectorAccountId)
                : null;
            $autoIntake = OdooAutoIntakeSettings::fromDataSourceSettings(
                is_array($source->settings) ? $source->settings : [],
            );

            $this->form->fill([
                'name' => $source->name,
                'base_url' => $account?->base_url,
                'odoo_db' => is_array($account?->settings) ? ($account->settings['odoo_db'] ?? '') : '',
                'key_expires_at' => is_array($account?->settings) ? ($account->settings['key_expires_at'] ?? null) : null,
                'reading_enabled' => $source->is_active,
                'write_key_expires_at' => is_array($writer?->settings) ? ($writer->settings['key_expires_at'] ?? null) : null,
                'write_enabled' => $writeSettings->writeEnabled,
                'return_names' => $writeSettings->returnsNames,
                'status_store' => ((array) $source->settings)[OdooWriteBackAdobeResolver::STORE] ?? null,
                'auto_intake_enabled' => $autoIntake->enabled,
            ]);
        } else {
            $this->form->fill([
                'name' => 'Odoo',
                'reading_enabled' => false,
            ]);
        }

        $this->refreshOdooHealth();
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('categories')->label(__('classification.title'))->color('gray')->url(ManageClassification::getUrl())->visible(fn (): bool => $this->dataSourceId !== null),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('odoo.connection.sections.reading'))
                    ->key('reading')
                    ->description(__('odoo.connection.sections.reading_description'))
                    ->schema([
                        TextInput::make('name')
                            ->label(__('odoo.connection.fields.name'))
                            ->required(),
                        TextInput::make('base_url')
                            ->label(__('odoo.connection.fields.base_url'))
                            ->url()
                            ->required(),
                        TextInput::make('odoo_db')
                            ->label(__('odoo.connection.fields.odoo_db')),
                        TextInput::make('api_key')
                            ->label(__('odoo.connection.fields.read_api_key'))
                            ->password()
                            ->revealable(false)
                            ->placeholder(fn (): ?string => $this->hasSavedKey(false) ? __('odoo.connection.hints.key_saved') : null)
                            ->helperText(fn (): ?string => $this->hasSavedKey(false) ? __('odoo.connection.hints.key_replace') : null)
                            ->dehydrated(true),
                        DatePicker::make('key_expires_at')
                            ->label(__('odoo.connection.fields.read_key_expires_at'))
                            ->required()
                            ->helperText(__('odoo.connection.hints.key_expires')),
                        Toggle::make('reading_enabled')
                            ->live()
                            ->label(__('odoo.connection.fields.reading_enabled'))
                            ->helperText(fn (): ?string => $this->readingVerified() ? null : __('odoo.connection.hints.verify_first'))
                            ->disabled(fn (): bool => ! $this->readingVerified()),
                        Toggle::make('auto_intake_enabled')
                            ->live()
                            ->label(__('odoo.connection.fields.auto_intake_enabled'))
                            ->helperText(__('odoo.connection.hints.auto_intake'))
                            ->disabled(fn (): bool => $this->dataSourceId === null),
                    ])
                    ->footerActions([
                        Action::make('verifyReading')
                            ->label(__('odoo.connection.actions.verify_reading'))
                            ->action(fn () => app()->call([$this, 'saveAndVerify'])),
                    ]),
                Section::make(__('odoo.write.section_title'))
                    ->key('writing')
                    ->description(__('odoo.write.section_description'))
                    ->schema([
                        TextInput::make('write_api_key')
                            ->label(__('odoo.write.fields.api_key'))
                            ->password()
                            ->revealable(false)
                            ->placeholder(fn (): ?string => $this->hasSavedKey(true) ? __('odoo.connection.hints.key_saved') : null)
                            ->helperText(fn (): ?string => $this->hasSavedKey(true) ? __('odoo.connection.hints.key_replace') : null)
                            ->dehydrated(true),
                        DatePicker::make('write_key_expires_at')
                            ->label(__('odoo.write.fields.key_expires_at'))
                            ->helperText(__('odoo.write.hints.key_expires')),
                        Toggle::make('write_enabled')
                            ->live()
                            ->label(__('odoo.write.fields.write_enabled'))
                            ->helperText(fn (): ?string => $this->writingVerified() ? null : __('odoo.write.hints.verify_first'))
                            ->disabled(fn (): bool => ! $this->writingVerified()),
                        Toggle::make('return_names')
                            ->live()
                            ->label(__('odoo.write.fields.return_names'))
                            ->helperText(__('odoo.write.hints.return_names'))
                            ->disabled(fn (): bool => ! $this->writingVerified()),
                        Select::make('status_store')
                            ->live()
                            ->label(__('odoo.write.fields.status_store'))
                            ->helperText(__('odoo.write.hints.status_store'))
                            ->options(fn (): array => $this->stores())
                            // One store is no choice.
                            ->visible(fn (): bool => count($this->stores()) > 1),
                    ])
                    ->footerActions([
                        Action::make('verifyWriting')
                            ->label(__('odoo.write.actions.verify_write'))
                            ->action(fn () => app()->call([$this, 'saveAndVerifyWriteKey'])),
                    ])
                    ->visible(fn (): bool => $this->dataSourceId !== null),
            ])
            ->statePath('data');
    }

    public function saveAndVerify(OdooConnectionSetupService $setup, OdooDataSourceLocator $locator): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        $workspace = app(WorkspaceContext::class)->current();
        $state = $this->form->getState();

        $existingAccountId = null;
        $existing = $locator->forWorkspace($workspace);
        if ($existing !== null) {
            $existingAccountId = OdooSourceSettings::from($existing)->connectorAccountId;
        }

        try {
            $result = $setup->saveAndVerify(
                $user,
                $workspace,
                (string) ($state['name'] ?? ''),
                (string) ($state['base_url'] ?? ''),
                filled($state['api_key'] ?? null) ? (string) $state['api_key'] : null,
                (string) ($state['key_expires_at'] ?? ''),
                filled($state['odoo_db'] ?? null) ? (string) $state['odoo_db'] : null,
                null,
                $existingAccountId,
            );
        } catch (\Throwable $throwable) {
            OdooUiExceptionMapper::notify($this, $throwable);

            return;
        }

        $this->dataSourceId = (string) $result['data_source']->id;
        $this->checkMessage = OdooConnectionCheckMessages::forResult($result['check']);

        if ($result['kept_previous']) {
            $this->data['api_key'] = null;
            Notification::make()
                ->title(__('odoo.connection.notifications.key_replace_failed'))
                ->body($this->checkMessage)
                ->danger()
                ->send();

            return;
        }

        $this->form->fill([
            ...$state,
            'api_key' => null,
            'reading_enabled' => $result['data_source']->is_active,
        ]);

        Notification::make()
            ->title(__('odoo.connection.notifications.saved'))
            ->success()
            ->send();

        $this->refreshOdooHealth();
    }

    public function updatedDataAutoIntakeEnabled(bool $value, OdooAutoIntakeService $autoIntake, OdooDataSourceLocator $locator): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        $workspace = app(WorkspaceContext::class)->current();
        $source = $locator->forWorkspace($workspace);

        if ($source === null) {
            return;
        }

        try {
            app(OdooConnectorAccess::class)->assertCanManage($user, $workspace);
            $autoIntake->setEnabled($source, $value);
        } catch (\Throwable $throwable) {
            OdooUiExceptionMapper::notify($this, $throwable);
            $settings = is_array($source->settings) ? $source->settings : [];
            $this->data['auto_intake_enabled'] = OdooAutoIntakeSettings::fromDataSourceSettings($settings)->enabled;
        }
    }

    public function updatedDataReturnNames(bool $value, OdooNameAutoReturn $nameReturn, OdooDataSourceLocator $locator): void
    {
        $user = Auth::user();
        $source = $locator->forWorkspace(app(WorkspaceContext::class)->current());
        if (! $user instanceof User || $source === null) {
            return;
        }

        try {
            $nameReturn->setEnabled($user, $source, $value);
        } catch (\Throwable $throwable) {
            OdooUiExceptionMapper::notify($this, $throwable);
            $this->data['return_names'] = OdooWriteSourceSettings::from($source)->returnsNames;
        }
    }

    public function updatedDataStatusStore(?string $value, OdooStatusRecheck $recheck, OdooDataSourceLocator $locator): void
    {
        $user = Auth::user();
        $source = $locator->forWorkspace(app(WorkspaceContext::class)->current());
        if (! $user instanceof User || $source === null) {
            return;
        }

        try {
            $recheck->nameStore($user, $source, filled($value) ? $value : null);
        } catch (\Throwable $throwable) {
            OdooUiExceptionMapper::notify($this, $throwable);
            $this->data['status_store'] = ((array) $source->settings)[OdooWriteBackAdobeResolver::STORE] ?? null;
        }
    }

    public function recheckHeld(OdooStatusRecheck $recheck, OdooDataSourceLocator $locator, OdooConnectorAccess $access): void
    {
        $user = Auth::user();
        $workspace = app(WorkspaceContext::class)->current();
        $source = $locator->forWorkspace($workspace);
        if (! $user instanceof User || $source === null) {
            return;
        }
        $access->assertCanManage($user, $workspace);
        Notification::make()->success()->title(__('odoo.held.rechecking', ['count' => $recheck->run($source, onlyHeld: true)]))->send();
    }

    /** @return array<string, array{count: int, products: array<int, string>}> reason => products whose status is not sent now */
    protected function heldStatuses(): array
    {
        return OdooStatusHold::query()->with('product:id,name')->latest('updated_at')->get()->groupBy('reason')
            ->map(static fn ($holds): array => ['count' => $holds->count(), 'products' => $holds->take(self::SHOWN)->pluck('product.name', 'product_id')->all()])->all();
    }

    /** @return array<string, string> */
    private function stores(): array
    {
        return OdooWriteBackAdobeResolver::stores((string) app(WorkspaceContext::class)->current()->id)->pluck('name', 'id')->all();
    }

    public function updatedDataReadingEnabled(bool $value, OdooConnectionSetupService $setup, OdooDataSourceLocator $locator): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        $workspace = app(WorkspaceContext::class)->current();
        $source = $locator->forWorkspace($workspace);

        if ($source === null) {
            return;
        }

        try {
            $setup->setReadingEnabled($user, $workspace, $source, $value);
        } catch (\Throwable $throwable) {
            OdooUiExceptionMapper::notify($this, $throwable);
            $this->data['reading_enabled'] = $source->is_active;
        }

        $this->refreshOdooHealth();
    }

    public function submitReplaceKey(OdooConnectionSetupService $setup, OdooDataSourceLocator $locator): void
    {
        $user = Auth::user();
        if (! $user instanceof User || $this->replacementKey === null || $this->replacementKey === '') {
            return;
        }

        $workspace = app(WorkspaceContext::class)->current();
        $source = $locator->forWorkspace($workspace);

        if ($source === null) {
            return;
        }

        $accountId = OdooSourceSettings::from($source)->connectorAccountId;
        $account = ConnectorAccount::withoutWorkspaceScope()->findOrFail($accountId);

        try {
            Gate::authorize('replaceCredentials', $account);
            $result = $setup->verifyAndReplaceApiKey($user, $workspace, $source, $account, $this->replacementKey);
        } catch (\Throwable $throwable) {
            OdooUiExceptionMapper::notify($this, $throwable);

            return;
        }

        if ($result['check']->status !== 'ok') {
            $this->checkMessage = OdooConnectionCheckMessages::forResult($result['check']);
            Notification::make()
                ->title(__('odoo.connection.notifications.key_replace_failed'))
                ->danger()
                ->send();

            return;
        }

        $this->replacementKey = null;
        $this->replacingKey = false;
        $this->checkMessage = OdooConnectionCheckMessages::forResult($result['check']);

        Notification::make()
            ->title(__('odoo.connection.notifications.key_replaced'))
            ->success()
            ->send();

        $this->refreshOdooHealth();
    }

    public function saveAndVerifyWriteKey(OdooWriterConnectionSetupService $writerSetup, OdooDataSourceLocator $locator): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        $workspace = app(WorkspaceContext::class)->current();
        $source = $locator->forWorkspace($workspace);
        if ($source === null) {
            return;
        }

        // Only the write fields are read here, so a gap in the reading section never blocks this step.
        $apiKey = trim((string) ($this->data['write_api_key'] ?? ''));
        $expiresAt = trim((string) ($this->data['write_key_expires_at'] ?? ''));
        $errors = [];

        if ($apiKey === '' && ! $this->hasSavedKey(true)) {
            $errors['data.write_api_key'] = __('odoo.write.validation.api_key_required');
        }

        if ($expiresAt === '') {
            $errors['data.write_key_expires_at'] = __('odoo.write.validation.key_expires_required');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $readerId = OdooSourceSettings::from($source)->connectorAccountId;
        $reader = ConnectorAccount::withoutWorkspaceScope()->findOrFail($readerId);

        try {
            $result = $writerSetup->saveAndVerifyWriteKey(
                $user,
                $workspace,
                $source,
                $reader,
                $apiKey !== '' ? $apiKey : null,
                $expiresAt,
            );
        } catch (\Throwable $throwable) {
            OdooUiExceptionMapper::notify($this, $throwable);

            return;
        }

        $this->resetValidation(['data.write_api_key', 'data.write_key_expires_at']);
        $this->data['write_api_key'] = null;
        $this->data['write_enabled'] = (bool) ($result['data_source']->settings['write_enabled'] ?? false);

        Notification::make()
            ->title(match (true) {
                $result['ok'] => __('odoo.write.notifications.verified'),
                $result['kept_previous'] => __('odoo.write.notifications.key_kept'),
                default => __('odoo.write.notifications.verify_failed'),
            })
            ->{$result['ok'] ? 'success' : 'danger'}()
            ->send();
    }

    public function updatedDataWriteEnabled(bool $value, OdooWriterConnectionSetupService $writerSetup, OdooDataSourceLocator $locator): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        $workspace = app(WorkspaceContext::class)->current();
        $source = $locator->forWorkspace($workspace);
        if ($source === null) {
            return;
        }

        try {
            $writerSetup->setWriteEnabled($user, $workspace, $source, $value);
        } catch (\Throwable $throwable) {
            OdooUiExceptionMapper::notify($this, $throwable);
            $this->data['write_enabled'] = OdooWriteSourceSettings::from($source)->writeEnabled;
        }
    }

    private function hasSavedKey(bool $write): bool
    {
        $source = $this->dataSourceId !== null
            ? DataSource::withoutWorkspaceScope()->find($this->dataSourceId)
            : null;

        if ($source === null) {
            return false;
        }

        $accountId = $write
            ? OdooWriteSourceSettings::from($source)->writeConnectorAccountId
            : OdooSourceSettings::from($source)->connectorAccountId;

        return $accountId !== null
            && filled(ConnectorAccount::withoutWorkspaceScope()->find($accountId)?->credentials['api_key'] ?? null);
    }

    private function readingVerified(): bool
    {
        if ($this->dataSourceId === null) {
            return false;
        }

        $source = DataSource::withoutWorkspaceScope()->find($this->dataSourceId);

        return (bool) (is_array($source?->settings) ? ($source->settings['reading_verified'] ?? false) : false);
    }

    private function writingVerified(): bool
    {
        if ($this->dataSourceId === null) {
            return false;
        }

        $source = DataSource::withoutWorkspaceScope()->find($this->dataSourceId);

        return (bool) (is_array($source?->settings) ? ($source->settings['writing_verified'] ?? false) : false);
    }
}
