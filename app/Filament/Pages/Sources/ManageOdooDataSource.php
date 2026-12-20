<?php

namespace App\Filament\Pages\Sources;

use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\User;
use App\Services\Sources\Odoo\OdooConnectionSetupService;
use App\Services\Sources\Odoo\OdooDataSourceLocator;
use App\Services\Sources\Odoo\OdooManualReadDispatchService;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooReconciler;
use App\Services\Sources\Odoo\OdooSourceHealth;
use App\Services\Sources\Odoo\OdooSourceSettings;
use App\Support\Connectors\ConnectorAuthorization;
use App\Support\Sources\Odoo\OdooConnectionCheckMessages;
use App\Support\Workspace\WorkspaceContext;
use Filament\Forms\Components\DatePicker;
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
use Livewire\Attributes\Locked;

class ManageOdooDataSource extends Page implements HasForms
{
    use InteractsWithForms;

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

            $this->form->fill([
                'name' => $source->name,
                'base_url' => $account?->base_url,
                'odoo_db' => is_array($account?->settings) ? ($account->settings['odoo_db'] ?? '') : '',
                'key_expires_at' => is_array($account?->settings) ? ($account->settings['key_expires_at'] ?? null) : null,
                'reading_enabled' => $source->is_active,
            ]);
        } else {
            $this->form->fill([
                'name' => 'Odoo',
                'reading_enabled' => false,
            ]);
        }

        $this->refreshHealth();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('odoo.connection.sections.connection'))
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
                            ->label(__('odoo.connection.fields.api_key'))
                            ->password()
                            ->revealable(false)
                            ->dehydrated(true),
                        DatePicker::make('key_expires_at')
                            ->label(__('odoo.connection.fields.key_expires_at'))
                            ->required()
                            ->helperText(__('odoo.connection.hints.key_expires')),
                        Toggle::make('reading_enabled')
                            ->label(__('odoo.connection.fields.reading_enabled'))
                            ->disabled(fn (): bool => ! $this->readingVerified()),
                    ]),
            ])
            ->statePath('data');
    }

    public function saveAndVerify(OdooConnectionSetupService $setup): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workspace = app(WorkspaceContext::class)->current();
        $state = $this->form->getState();

        $existingAccountId = null;
        if ($this->dataSourceId !== null) {
            $source = DataSource::withoutWorkspaceScope()->find($this->dataSourceId);
            if ($source !== null) {
                $existingAccountId = OdooSourceSettings::from($source)->connectorAccountId;
            }
        }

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

        $this->dataSourceId = (string) $result['data_source']->id;
        $this->checkMessage = OdooConnectionCheckMessages::forResult($result['check']);
        $this->form->fill([
            ...$state,
            'api_key' => null,
            'reading_enabled' => $result['data_source']->is_active,
        ]);

        Notification::make()
            ->title(__('odoo.connection.notifications.saved'))
            ->success()
            ->send();

        $this->refreshHealth();
    }

    public function updatedDataReadingEnabled(bool $value, OdooConnectionSetupService $setup): void
    {
        if ($this->dataSourceId === null) {
            return;
        }

        $source = DataSource::withoutWorkspaceScope()->find($this->dataSourceId);

        if ($source === null) {
            return;
        }

        try {
            $setup->setReadingEnabled($source, $value);
        } catch (\Throwable $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
            $this->data['reading_enabled'] = $source->is_active;
        }

        $this->refreshHealth();
    }

    public function submitReplaceKey(OdooConnectionSetupService $setup): void
    {
        if ($this->dataSourceId === null || $this->replacementKey === null || $this->replacementKey === '') {
            return;
        }

        $source = DataSource::withoutWorkspaceScope()->findOrFail($this->dataSourceId);
        $accountId = OdooSourceSettings::from($source)->connectorAccountId;
        $account = ConnectorAccount::withoutWorkspaceScope()->findOrFail($accountId);

        Gate::authorize('replaceCredentials', $account);

        $setup->replaceApiKey($account, $this->replacementKey);
        $this->replacementKey = null;
        $this->replacingKey = false;

        Notification::make()
            ->title(__('odoo.connection.notifications.key_replaced'))
            ->success()
            ->send();
    }

    public function dispatchReadNow(OdooManualReadDispatchService $dispatch): void
    {
        if ($this->dataSourceId === null) {
            return;
        }

        $source = DataSource::withoutWorkspaceScope()->findOrFail($this->dataSourceId);
        $dispatch->dispatch($source);

        Notification::make()
            ->title(__('odoo.health.read_now.queued'))
            ->success()
            ->send();
    }

    public function acknowledgeShrink(OdooReconciler $reconciler): void
    {
        if ($this->dataSourceId === null) {
            return;
        }

        $source = DataSource::withoutWorkspaceScope()->findOrFail($this->dataSourceId);
        $reconciler->acknowledgeShrink($source, OdooProductReader::SCOPE_TEMPLATE);
        $reconciler->acknowledgeShrink($source, OdooProductReader::SCOPE_VARIANT);
        Notification::make()->title(__('odoo.health.shrink.acknowledged'))->success()->send();
        $this->refreshHealth();
    }

    public ?array $healthView = null;

    private function readingVerified(): bool
    {
        if ($this->dataSourceId === null) {
            return false;
        }

        $source = DataSource::withoutWorkspaceScope()->find($this->dataSourceId);

        return (bool) (is_array($source?->settings) ? ($source->settings['reading_verified'] ?? false) : false);
    }

    private function refreshHealth(): void
    {
        if ($this->dataSourceId === null) {
            $this->healthView = null;

            return;
        }

        $source = DataSource::withoutWorkspaceScope()->find($this->dataSourceId);

        if ($source === null) {
            $this->healthView = null;

            return;
        }

        $health = app(OdooSourceHealth::class);
        $report = $health->for($source);

        $this->healthView = [
            'chip' => $health->chipStatus($source, $report),
            'queued' => $health->queuedUnlinkedCount($source),
            'dismissed' => $health->dismissedCount($source),
            'conflicts' => $health->openConflictCount($source),
            'last_success' => $health->lastSuccessfulReadAt($source)?->toIso8601String(),
            'next_read' => $health->nextScheduledReadAt($source)?->toIso8601String(),
            'key_warnings' => $report->keyWarnings,
            'scopes' => $report->scopes,
            'can_read_now' => app(OdooManualReadDispatchService::class)->canDispatchNow($source),
        ];
    }
}
