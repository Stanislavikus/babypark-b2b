<?php

namespace App\Filament\Pages\Sync;

use App\Enums\ConnectorDiscoveryRunStatus;
use App\Filament\Pages\Sync\Concerns\ResolvesMagentoWorkbenchTabAccess;
use App\Filament\Resources\ConnectorAccountResource;
use App\Filament\Resources\FieldDefinitionResource;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDiscoveryRun;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Connectors\AuthoritativeConnectorSchemaSnapshotResolver;
use App\Services\Connectors\ConnectorDiscoveryDispatchPort;
use App\Services\Fields\FieldCardChangedException;
use App\Services\Sync\ChannelUnitService;
use App\Services\Sync\FieldMappingAuthorizationService;
use App\Services\Sync\FieldOptionMappingEligibilityResolver;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Connectors\AdobePaaS\AdobeFieldOptionMappingOptionContext;
use App\Support\Connectors\AdobePaaS\AdobeProductAttributeSetMaterializationResult;
use App\Support\Connectors\ConnectorAccountCapabilityPresentation;
use App\Support\Connectors\ConnectorAccountUiState;
use App\Support\Connectors\ConnectorAuthorization;
use App\Support\Connectors\ConnectorSafeMessagePresenter;
use App\Support\Connectors\Exceptions\ConnectorAccountDisabledException;
use App\Support\Connectors\Exceptions\ConnectorDiscoverySourceResolutionException;
use App\Support\Fields\MeasureUnits;
use App\Support\Sync\EffectiveFieldMappingResolver;
use App\Support\Sync\Exceptions\FieldMappingConflictException;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
use App\Support\Sync\Exceptions\SyncConfigurationNotFoundException;
use App\Support\Sync\FieldMappingGlobalScopeExternalKeyPolicy;
use App\Support\Sync\FieldMappingPresentation\FieldMappingSafeMessagePresenter;
use App\Support\Sync\FieldMappingPresentation\SyncFieldMappingRowPresenter;
use App\Support\Sync\FieldMappingPresentation\SyncFieldMappingRowState;
use App\Support\Sync\FieldMappingReadModel\DiscoveredExternalFieldChoice;
use App\Support\Sync\FieldMappingReadModel\FieldMappingInternalRow;
use App\Support\Sync\FieldMappingReadModel\FieldMappingReadModel;
use App\Support\Workspace\Rbac\Concerns\RequiresFreshWorkspaceMappingPermission;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Throwable;

class ManageSyncFieldMappings extends Page implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use RequiresFreshWorkspaceMappingPermission;
    use ResolvesMagentoWorkbenchTabAccess;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'sync-mappings/{account}/{configuration}';

    protected string $view = 'filament.pages.sync.manage-sync-field-mappings';

    #[Locked]
    public string $accountId;

    #[Locked]
    public string $configurationId;

    public string $platformName = '';

    #[Locked]
    public ?string $unitSeen = null;

    public string $accountName = '';

    public bool $discoveryAvailable = false;

    public bool $canMutate = false;

    public ?string $availableFieldsUrl = null;

    public bool $showDiscoveryRefreshAction = false;

    /** @var array{enabled: bool, label: string, disabled_reason: ?string} */
    public array $discoveryActionState = ['enabled' => false, 'label' => '', 'disabled_reason' => null];

    public bool $availableFieldsHasActiveRefresh = false;

    public bool $availableFieldsNeverChecked = false;

    public ?string $availableFieldsRefreshingLabel = null;

    public ?string $availableFieldsRefreshingColor = null;

    public ?string $availableFieldsFailureMessage = null;

    public ?string $availableFieldsCheckedAt = null;

    public ?int $availableFieldsFieldCount = null;

    #[Url(as: 'search')]
    public ?string $search = '';

    #[Url(as: 'status')]
    public ?string $statusFilter = 'all';

    #[Url(as: 'set')]
    public ?string $setFilter = 'all';

    public bool $showMagentoWorkbenchShell = false;

    public string $accountNameForWorkbench = '';

    /** @var array<string, string> */
    public array $attributeSetFilterOptions = [];

    /** @var array<string, list<string>> */
    public array $setMemberKeys = [];

    public ?string $attributeSetEffectiveSummary = null;

    /** @var list<array<string, mixed>> */
    public array $attributeSetAttentionRows = [];

    /** @var list<array{id: string, name: string, attribute_count: int, mapped_count: int}> */
    public array $magentoAttributeSetCards = [];

    /** @var list<array<string, mixed>> */
    public array $displayRows = [];

    public ?string $progressSummary = null;

    /** @var array<string, string> */
    public array $eligibleBindingOptions = [];

    /** @var array<string, string> */
    public array $externalFieldOptions = [];

    /** @var list<string> */
    public array $mappedBindingScopes = [];

    /** @var array<string, string> field of the catalogue by its binding */
    private array $fieldIds = [];

    public static function canAccess(array $parameters = []): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && app(ConnectorAuthorization::class)->canReadSyncMappings(
                $user,
                app(WorkspaceContext::class)->current(),
            );
    }

    public function getTitle(): string|Htmlable
    {
        return __('sync_mappings.title');
    }

    public function getHeading(): string|Htmlable|null
    {
        return $this->showMagentoWorkbenchShell ? null : parent::getHeading();
    }

    public function mount(string $account, string $configuration): void
    {
        $workspace = $this->resolveMappingWorkspace();
        $resolvedAccount = $this->resolveAccount($account, $workspace);

        $this->accountId = (string) $resolvedAccount->getKey();

        if (! $this->syncConfigurationBelongsToAccount($workspace, $resolvedAccount, $configuration)) {
            abort(404);
        }

        $this->configurationId = $configuration;
        $this->accountName = $resolvedAccount->name;
        $this->accountNameForWorkbench = $resolvedAccount->name;
        $this->platformName = $resolvedAccount->connectorDefinition->name;

        $this->showMagentoWorkbenchShell = $resolvedAccount->connectorDefinition?->code === 'adobe_commerce';

        if ($this->showMagentoWorkbenchShell) {
            $this->resolveMagentoWorkbenchTabAccess($this->accountId);
        }

        $this->refreshReadModel();
    }

    public function updatedSearch(): void
    {
        $this->refreshDisplayRows();
    }

    public function updatedStatusFilter(): void
    {
        $this->refreshDisplayRows();
    }

    public function updatedSetFilter(): void
    {
        $this->refreshDisplayRows();
    }

    public function refreshDiscoveryState(): void
    {
        if (! $this->showDiscoveryRefreshAction) {
            return;
        }

        $workspace = $this->resolveMappingWorkspace();
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($this->accountId)
            ->with(['connectorDefinition'])
            ->first();

        if ($account === null) {
            return;
        }

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $account = app(ConnectorAccountCapabilityPresentation::class)->sanitizeRecord($account, $user, $workspace);
        $this->hydrateDiscoveryPresentation($workspace, $account);
    }

    public function runDiscovery(): void
    {
        if (! $this->showDiscoveryRefreshAction) {
            abort(403);
        }

        if (! $this->discoveryActionState['enabled']) {
            abort(403);
        }

        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $workspace = $this->resolveMappingWorkspace();
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($this->accountId)
            ->firstOrFail();

        Gate::forUser($actor)->authorize('runDiscovery', $account);

        try {
            $decision = app(ConnectorDiscoveryDispatchPort::class)->executeManual(
                $actor,
                $workspace->id,
                $account->getKey(),
            );

            $run = ConnectorDiscoveryRun::query()->findOrFail($decision->discoveryRunId);

            $this->refreshDiscoveryState();

            app(AdobeFieldOptionMappingOptionContext::class)->invalidateCachedCatalogsForAccount(
                $workspace->id,
                $account->getKey(),
            );

            $presenter = app(ConnectorSafeMessagePresenter::class);

            if (! $decision->shouldDispatch) {
                Notification::make()
                    ->success()
                    ->title(__('connectors.ui.notifications.available_fields_refresh_reused'))
                    ->send();
            } elseif (in_array($run->status, [
                ConnectorDiscoveryRunStatus::Queued,
                ConnectorDiscoveryRunStatus::Running,
            ], true)) {
                Notification::make()
                    ->success()
                    ->title(__('connectors.ui.notifications.available_fields_refresh_started'))
                    ->send();
            } elseif ($run->status === ConnectorDiscoveryRunStatus::Failed) {
                Notification::make()
                    ->danger()
                    ->title(__('connectors.ui.notifications.available_fields_refresh_failed'))
                    ->body($presenter->present($run->user_message_key))
                    ->send();
            }
        } catch (AuthorizationException) {
            abort(403);
        } catch (ConnectorDiscoverySourceResolutionException) {
            Notification::make()
                ->danger()
                ->title(__('connectors.ui.notifications.available_fields_refresh_failed'))
                ->body(__('connectors.errors.discovery_source_unavailable'))
                ->send();
        } catch (ConnectorAccountDisabledException) {
            Notification::make()
                ->danger()
                ->title(__('connectors.ui.notifications.available_fields_refresh_failed'))
                ->body(__('connectors.errors.account_disabled'))
                ->send();
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->danger()
                ->title(__('connectors.ui.notifications.action_failed'))
                ->send();
        }
    }

    public function confirmMapping(
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId = null,
    ): void {
        if (! $this->canMutate || ! $this->discoveryAvailable) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            app(FieldMappingAuthorizationService::class)->confirm(
                $user,
                $this->resolveMappingWorkspace()->id,
                $this->accountId,
                $this->configurationId,
                $fieldBindingId,
                $externalFieldKey,
                $adobeProductAttributeSetId,
            );

            Notification::make()
                ->title(__('sync_mappings.notifications.confirmed'))
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (FieldMappingConflictException|FieldMappingValidationException $exception) {
            $this->notifyMappingFailure($exception);
        }

        $this->refreshReadModel();
    }

    public function removeMappingAction(): Action
    {
        return Action::make('removeMapping')
            ->requiresConfirmation()
            ->modalHeading(__('sync_mappings.actions.remove_confirm_heading'))
            ->modalDescription(function (array $arguments): string {
                $count = (int) ($arguments['optionMappingCount'] ?? 0);

                return __('sync_mappings.actions.remove_confirm_body', [
                    'field' => $arguments['internalLabel'] ?? '',
                    'scope' => $arguments['scopeLabel'] ?? __('sync_mappings.scope.global'),
                    'count' => $count,
                ]);
            })
            ->action(function (array $arguments): void {
                $this->removeMapping(
                    $arguments['fieldBindingId'] ?? '',
                    $arguments['externalFieldKey'] ?? '',
                    $arguments['adobeProductAttributeSetId'] ?? null,
                );
            });
    }

    public function removeMapping(
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId = null,
    ): void {
        if (! $this->canMutate) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            app(FieldMappingAuthorizationService::class)->remove(
                $user,
                $this->resolveMappingWorkspace()->id,
                $this->accountId,
                $this->configurationId,
                $fieldBindingId,
                $externalFieldKey,
                $adobeProductAttributeSetId,
            );

            Notification::make()
                ->title(__('sync_mappings.notifications.removed'))
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (FieldMappingConflictException|FieldMappingValidationException $exception) {
            $this->notifyMappingFailure($exception);
        }

        $this->refreshReadModel();
    }

    /** The same card of a field as beside the list «Поля товару». */
    public function openFieldAction(): Action
    {
        return Action::make('openField')
            ->slideOver()
            ->modalHeading(__('field_card.title'))
            ->modalContent(fn (array $arguments): View => view('filament.pages.sync.partials.field-card', ['fieldId' => (string) ($arguments['fieldId'] ?? '')]))
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            ->modalAutofocus(false);
    }

    #[On('field-measure-saved')]
    public function fieldSaved(): void
    {
        $this->refreshReadModel();
    }

    /** The unit of the attribute for a number, with the unit the attribute states itself already chosen. */
    private function unitOfAttribute(?string $fieldBindingId = null): Select
    {
        $field = static function (Get $get) use ($fieldBindingId): ?FieldDefinition {
            $binding = $fieldBindingId ?? $get('field_binding_id');

            return blank($binding) ? null : FieldBinding::query()->with('fieldDefinition')->find($binding)?->fieldDefinition;
        };
        $component = null;

        return $component = FieldDefinitionResource::channelUnit(
            'external_unit',
            static function () use (&$component, $field): ?FieldDefinition {
                return $field($component->makeGetUtility());
            },
            function () use (&$component): ?string {
                return $this->statedUnit($component->makeGetUtility()('external_field_key'));
            },
        )
            ->label(__('field_card.channel_unit', ['channel' => $this->accountName]))
            ->visible(static fn (Get $get): bool => filled($get('external_field_key')) && ! app(ChannelUnitService::class)->isSetByShop((string) $get('external_field_key')) && (bool) $field($get)?->isNumeric());
    }

    private function statedUnit(mixed $externalFieldKey): ?string
    {
        return blank($externalFieldKey) ? null : app(ChannelUnitService::class)->stated($this->accountId, (string) $externalFieldKey);
    }

    /** What the dialog starts with: the unit a person has already chosen for this attribute, in any set; nothing chosen shows the one it states. */
    private function startWithUnit(Set $set, mixed $fieldBindingId, mixed $externalFieldKey): void
    {
        $this->unitSeen = blank($fieldBindingId) || blank($externalFieldKey) ? null
            : app(ChannelUnitService::class)->chosen($this->configurationId, (string) $fieldBindingId, (string) $externalFieldKey);
        $set('external_unit', $this->unitSeen);
    }

    /**
     * Saves the mapping and its unit together. The unit goes along only when the person has changed it; when somebody else has changed it
     * meanwhile, nothing is saved and the person decides, as in the card of the field.
     *
     * @param  array<string, mixed>  $data
     */
    private function saveMapping(User $user, string $fieldBindingId, ?string $currentExternalFieldKey, string $externalFieldKey, ?string $adobeProductAttributeSetId, array $data): void
    {
        $unit = ($data['external_unit'] ?? null) ?: null;
        $choice = array_key_exists('external_unit', $data) && $unit !== $this->unitSeen ? ['unit' => $unit, 'seen' => $this->unitSeen] : null;
        try {
            app(FieldMappingAuthorizationService::class)->link(
                $user, $this->resolveMappingWorkspace()->id, $this->accountId, $this->configurationId,
                $fieldBindingId, $currentExternalFieldKey, $externalFieldKey, $adobeProductAttributeSetId, $choice,
            );
        } catch (FieldCardChangedException $exception) {
            // The person has seen the new unit now, so the second «save» is a decision.
            $this->unitSeen = $exception->now['external_unit'];
            $this->refuseUnit(__('field_card.changed_by_other', [
                'value' => $this->unitSeen === null ? __('field_card.no_choice') : MeasureUnits::symbol($this->unitSeen, app()->getLocale()),
            ]));
        } catch (InvalidArgumentException $exception) {
            if ($unit === null) {
                throw $exception;
            }
            // The unit of the field itself has been changed meanwhile.
            $this->refuseUnit(__('field_card.channel_mismatch', ['channel' => $this->accountName, 'unit' => MeasureUnits::symbol($unit, app()->getLocale())]));
        }
    }

    private function refuseUnit(string $message): never
    {
        throw ValidationException::withMessages(['mountedActions.'.array_key_last($this->mountedActions).'.data.external_unit' => $message]);
    }

    public function addMappingAction(): Action
    {
        return Action::make('addMapping')
            ->label(__('sync_mappings.actions.add_mapping'))
            ->modalHeading(__('sync_mappings.actions.add_mapping_heading'))
            ->modalSubmitActionLabel(__('sync_mappings.actions.save'))
            ->schema([
                Select::make('adobe_product_attribute_set_id')
                    ->label(__('sync_mappings.filters.attribute_set'))
                    ->options(fn (): array => ['global' => __('sync_mappings.scope.global')] + $this->scopedAttributeSetSelectOptions())
                    ->default('global')
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('field_binding_id', null);
                        $set('external_field_key', null);
                    }),
                Select::make('field_binding_id')
                    ->label(__('sync_mappings.columns.catalog_field'))
                    ->options(fn (Get $get): array => $this->addMappingBindingOptions($get('adobe_product_attribute_set_id')))
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(fn (Get $get, Set $set, ?string $state) => $this->startWithUnit($set, $state, $get('external_field_key')))
                    ->required(),
                Select::make('external_field_key')
                    ->label(__('sync_mappings.columns.platform_field', ['platform' => $this->platformName]))
                    ->options(fn (Get $get): array => $this->addMappingExternalFieldOptions($get('adobe_product_attribute_set_id')))
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(fn (Get $get, Set $set, ?string $state) => $this->startWithUnit($set, $get('field_binding_id'), $state))
                    ->required(),
                $this->unitOfAttribute(),
            ])
            ->action(function (array $data): void {
                $this->performConfirmMapping(
                    $data['field_binding_id'] ?? '',
                    $data['external_field_key'] ?? '',
                    $this->nullableSetId($data['adobe_product_attribute_set_id'] ?? null),
                    $data,
                );
            });
    }

    public function changeMappingAction(): Action
    {
        return Action::make('changeMapping')
            ->modalHeading(__('sync_mappings.actions.change_heading'))
            ->modalSubmitActionLabel(__('sync_mappings.actions.save'))
            ->schema(fn (array $arguments): array => [
                Select::make('external_field_key')
                    ->label(__('sync_mappings.columns.platform_field', ['platform' => $this->platformName]))
                    ->options(fn (): array => $this->externalFieldOptions)
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(fn (Set $set, ?string $state) => $this->startWithUnit($set, $arguments['fieldBindingId'] ?? null, $state))
                    ->required(),
                $this->unitOfAttribute((string) ($arguments['fieldBindingId'] ?? '')),
            ])
            ->action(function (array $data, array $arguments): void {
                if (! $this->canMutate || ! $this->discoveryAvailable) {
                    abort(403);
                }

                $user = Auth::user();
                abort_unless($user instanceof User, 403);

                $fieldBindingId = $arguments['fieldBindingId'] ?? '';
                $currentExternalFieldKey = $arguments['externalFieldKey'] ?? '';
                $newExternalFieldKey = $data['external_field_key'] ?? '';
                $adobeProductAttributeSetId = $arguments['adobeProductAttributeSetId'] ?? null;

                try {
                    $this->saveMapping($user, $fieldBindingId, $currentExternalFieldKey ?: null, $newExternalFieldKey, $adobeProductAttributeSetId, $data);

                    Notification::make()
                        ->title(__('sync_mappings.notifications.changed'))
                        ->success()
                        ->send();
                } catch (AuthorizationException) {
                    abort(403);
                } catch (FieldMappingConflictException|FieldMappingValidationException $exception) {
                    $this->notifyMappingFailure($exception);
                }

                $this->refreshReadModel();
            });
    }

    public function changeSetAction(): Action
    {
        return Action::make('changeSet')
            ->modalHeading(__('sync_mappings.actions.change_set_heading'))
            ->modalSubmitActionLabel(__('sync_mappings.actions.save'))
            ->modalDescription(function (array $arguments): string {
                $count = (int) ($arguments['optionMappingCount'] ?? 0);

                if ($count <= 0) {
                    return '';
                }

                return __('sync_mappings.actions.change_set_option_values_notice', ['count' => $count]);
            })
            ->fillForm(fn (array $arguments): array => [
                'to_adobe_product_attribute_set_id' => $arguments['adobeProductAttributeSetId'] === null
                    ? 'global'
                    : ($arguments['adobeProductAttributeSetId'] ?? 'global'),
            ])
            ->schema([
                Select::make('to_adobe_product_attribute_set_id')
                    ->label(__('sync_mappings.filters.attribute_set'))
                    ->options(fn (): array => ['global' => __('sync_mappings.scope.global')] + $this->scopedAttributeSetSelectOptions())
                    ->native(false),
            ])
            ->action(function (array $data, array $arguments): void {
                if (! $this->canMutate) {
                    abort(403);
                }

                $user = Auth::user();
                abort_unless($user instanceof User, 403);

                try {
                    app(FieldMappingAuthorizationService::class)->changeScope(
                        $user,
                        $this->resolveMappingWorkspace()->id,
                        $this->accountId,
                        $this->configurationId,
                        $arguments['fieldBindingId'] ?? '',
                        $arguments['externalFieldKey'] ?? '',
                        $arguments['adobeProductAttributeSetId'] ?? null,
                        $this->nullableSetId($data['to_adobe_product_attribute_set_id'] ?? null),
                    );

                    Notification::make()
                        ->title(__('sync_mappings.notifications.scope_changed'))
                        ->success()
                        ->send();
                } catch (AuthorizationException) {
                    abort(403);
                } catch (FieldMappingConflictException|FieldMappingValidationException $exception) {
                    $this->notifyMappingFailure($exception);
                }

                $this->refreshReadModel();
            });
    }

    public function materializeSetFieldsAction(): Action
    {
        return Action::make('materializeSetFields')
            ->label(__('sync_mappings.magento_sets.materialize_action'))
            ->requiresConfirmation()
            ->modalHeading(__('sync_mappings.magento_sets.materialize_heading'))
            ->modalDescription(function (array $arguments): Htmlable {
                $user = Auth::user();
                abort_unless($user instanceof User, 403);

                $preview = app(FieldMappingAuthorizationService::class)->materializeAdobeAttributeSetFields(
                    $user,
                    $this->resolveMappingWorkspace()->id,
                    $this->accountId,
                    $this->configurationId,
                    (string) ($arguments['setId'] ?? ''),
                    dryRun: true,
                );

                return $this->materializeSetFieldsPreviewDescription($preview);
            })
            ->action(function (array $arguments): void {
                if (! $this->canMutate || ! $this->discoveryAvailable) {
                    abort(403);
                }

                $user = Auth::user();
                abort_unless($user instanceof User, 403);

                try {
                    $result = app(FieldMappingAuthorizationService::class)->materializeAdobeAttributeSetFields(
                        $user,
                        $this->resolveMappingWorkspace()->id,
                        $this->accountId,
                        $this->configurationId,
                        (string) ($arguments['setId'] ?? ''),
                        dryRun: false,
                    );

                    Notification::make()
                        ->title(__('sync_mappings.magento_sets.materialize_done'))
                        ->body($this->materializeSetFieldsPreviewDescription($result))
                        ->success()
                        ->send();
                } catch (AuthorizationException) {
                    abort(403);
                } catch (FieldMappingConflictException|FieldMappingValidationException $exception) {
                    $this->notifyMappingFailure($exception);
                } catch (Throwable $exception) {
                    report($exception);

                    Notification::make()
                        ->title(__('sync_mappings.notifications.failed'))
                        ->body(__('sync_mappings.magento_sets.materialize_fields_failed_log_body'))
                        ->danger()
                        ->send();
                }

                $this->refreshReadModel();
            });
    }

    protected function performConfirmMapping(
        string $fieldBindingId,
        string $externalFieldKey,
        ?string $adobeProductAttributeSetId,
        array $data = [],
    ): void {
        if (! $this->canMutate || ! $this->discoveryAvailable) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            $this->saveMapping($user, $fieldBindingId, null, $externalFieldKey, $adobeProductAttributeSetId, $data);

            Notification::make()
                ->title(__('sync_mappings.notifications.confirmed'))
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (FieldMappingConflictException|FieldMappingValidationException $exception) {
            $this->notifyMappingFailure($exception);
        }

        $this->refreshReadModel();
    }

    protected function refreshReadModel(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workspace = $this->resolveMappingWorkspace();

        $this->canMutate = $this->workspaceAllowsMutation($user, $workspace);

        $this->showDiscoveryRefreshAction = app(ConnectorAuthorization::class)->canDiscoveryControl($user, $workspace)
            && config('connectors.discovery.manual_trigger_enabled');

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($this->accountId)
            ->with(['connectorDefinition'])
            ->first();

        if ($account !== null) {
            $uiState = app(ConnectorAccountUiState::class);
            $this->discoveryActionState = $uiState->manualDiscoveryActionState($account);
            $account = app(ConnectorAccountCapabilityPresentation::class)->sanitizeRecord($account, $user, $workspace);
            $this->hydrateDiscoveryPresentation($workspace, $account);
        }

        try {
            $readModel = app(FieldMappingAuthorizationService::class)->projectReadModel(
                $user,
                $workspace->id,
                $this->accountId,
                $this->configurationId,
            );
        } catch (SyncConfigurationNotFoundException) {
            abort(404);
        }

        $this->discoveryAvailable = $readModel->discoveryAvailable;
        $this->externalFieldOptions = $this->buildExternalFieldOptions($readModel);
        $this->availableFieldsUrl = $this->buildAvailableFieldsUrl($workspace);
        $this->setMemberKeys = $readModel->setMemberKeys;
        $this->eligibleBindingOptions = $this->buildEligibleBindingOptions($readModel);
        $this->attributeSetFilterOptions = $this->buildAttributeSetFilterOptions($readModel);
        $this->attributeSetAttentionRows = array_map(
            static fn ($attention): array => [
                'label' => $attention->label,
                'message' => __('sync_mappings.attribute_set_attention.effective_external_key_conflict', [
                    'set' => $attention->label,
                ]),
            ],
            $readModel->attributeSetAttention,
        );
        $this->attributeSetEffectiveSummary = $this->buildAttributeSetEffectiveSummary($readModel);
        $this->magentoAttributeSetCards = $this->showMagentoWorkbenchShell
            ? $this->buildMagentoAttributeSetCards($readModel)
            : [];

        $this->mappedBindingScopes = $this->buildMappedBindingScopes($readModel);

        $this->refreshDisplayRows($readModel);
    }

    /**
     * @return list<array{id: string, name: string, attribute_count: int, mapped_count: int}>
     */
    protected function buildMagentoAttributeSetCards(FieldMappingReadModel $readModel): array
    {
        $payload = [];

        foreach ($readModel->internalRows as $row) {
            if ($row->existingExternalFieldKey === null) {
                continue;
            }

            $payload[] = [
                'field_binding_id' => $row->fieldBindingId,
                'external_field_key' => $row->existingExternalFieldKey,
                'attribute_set_scope' => $row->providerAttributeSetScope,
            ];
        }

        $cards = [];

        foreach ($readModel->availableSets as $set) {
            $memberKeys = $readModel->setMemberKeys[$set->adobeProductAttributeSetId] ?? [];
            $effective = EffectiveFieldMappingResolver::forAttributeSet($payload, $set->providerAttributeSetId);
            $mappedMemberKeys = [];

            foreach ($effective as $mapping) {
                $key = $mapping['external_field_key'] ?? null;

                if (is_string($key) && $key !== '' && in_array($key, $memberKeys, true)) {
                    $mappedMemberKeys[$key] = true;
                }
            }

            $cards[] = [
                'id' => $set->adobeProductAttributeSetId,
                'name' => $set->label,
                'attribute_count' => count($memberKeys),
                'mapped_count' => count($mappedMemberKeys),
            ];
        }

        return $cards;
    }

    public function applyAttributeSetCardFilter(string $setId): void
    {
        $this->setFilter = $setId;
        $this->refreshDisplayRows();
    }

    /**
     * @return array<string, string>
     */
    protected function scopedAttributeSetSelectOptions(): array
    {
        $options = [];

        foreach ($this->attributeSetFilterOptions as $id => $label) {
            if ($id === 'all' || $id === 'global') {
                continue;
            }

            $options[$id] = $label;
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    protected function buildAttributeSetFilterOptions(FieldMappingReadModel $readModel): array
    {
        $options = [
            'all' => __('sync_mappings.filters.attribute_set_all'),
            'global' => __('sync_mappings.scope.global'),
        ];

        foreach ($readModel->availableSets as $set) {
            $options[$set->adobeProductAttributeSetId] = $set->label;
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    protected function buildEligibleBindingOptions(FieldMappingReadModel $readModel): array
    {
        $options = [];

        foreach ($readModel->eligibleBindings as $binding) {
            $options[$binding->fieldBindingId] = $binding->label;
        }

        return $options;
    }

    protected function buildAttributeSetEffectiveSummary(FieldMappingReadModel $readModel): ?string
    {
        $filter = $this->setFilter ?? 'all';

        if ($filter === 'all' || $filter === 'global') {
            return null;
        }

        $selectedSet = null;

        foreach ($readModel->availableSets as $set) {
            if ($set->adobeProductAttributeSetId === $filter) {
                $selectedSet = $set;
                break;
            }
        }

        if ($selectedSet === null) {
            return null;
        }

        $payload = [];

        foreach ($readModel->internalRows as $row) {
            if ($row->existingExternalFieldKey === null) {
                continue;
            }

            $payload[] = [
                'field_binding_id' => $row->fieldBindingId,
                'external_field_key' => $row->existingExternalFieldKey,
                'attribute_set_scope' => $row->providerAttributeSetScope,
            ];
        }

        $effective = EffectiveFieldMappingResolver::forAttributeSet($payload, $selectedSet->providerAttributeSetId);

        return __('sync_mappings.attribute_set_effective_summary', [
            'set' => $selectedSet->label,
            'count' => count($effective),
        ]);
    }

    protected function nullableSetId(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || $value === 'global') {
            return null;
        }

        return $value;
    }

    /**
     * @return array<string, string>
     */
    protected function addMappingBindingOptions(mixed $scopeSetId): array
    {
        $mappedBindingIds = $this->mappedBindingIdsForScope($scopeSetId);
        $options = [];

        foreach ($this->eligibleBindingOptions as $bindingId => $label) {
            if (isset($mappedBindingIds[$bindingId])) {
                continue;
            }

            $options[$bindingId] = $label;
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    protected function addMappingExternalFieldOptions(mixed $scopeSetId): array
    {
        $setId = $this->nullableSetId(is_string($scopeSetId) ? $scopeSetId : null);

        if ($setId === null) {
            return $this->externalFieldOptions;
        }

        $memberKeys = $this->setMemberKeys[$setId] ?? [];
        $options = [];

        foreach ($memberKeys as $key) {
            if (FieldMappingGlobalScopeExternalKeyPolicy::isGlobalScopeOnly($key)) {
                continue;
            }

            $options[$key] = $this->externalFieldOptions[$key] ?? $key;
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    protected function buildMappedBindingScopes(FieldMappingReadModel $readModel): array
    {
        $scopes = [];

        foreach ($readModel->internalRows as $row) {
            if ($row->existingExternalFieldKey === null) {
                continue;
            }

            $scopeKey = $row->adobeProductAttributeSetId ?? 'global';
            $scopes[] = $row->fieldBindingId.'|'.$scopeKey;
        }

        return $scopes;
    }

    protected function mappedBindingIdsForScope(mixed $scopeSetId): array
    {
        $targetScopeKey = $this->nullableSetId(is_string($scopeSetId) ? $scopeSetId : null) ?? 'global';
        $mapped = [];

        foreach ($this->mappedBindingScopes as $scopedKey) {
            $parts = explode('|', $scopedKey, 2);
            $bindingId = $parts[0] ?? '';
            $scope = $parts[1] ?? 'global';

            if ($bindingId !== '' && $scope === $targetScopeKey) {
                $mapped[$bindingId] = true;
            }
        }

        return $mapped;
    }

    private function hydrateDiscoveryPresentation(Workspace $workspace, ConnectorAccount $account): void
    {
        if (! $this->showDiscoveryRefreshAction) {
            $this->availableFieldsHasActiveRefresh = false;
            $this->availableFieldsNeverChecked = false;
            $this->availableFieldsRefreshingLabel = null;
            $this->availableFieldsRefreshingColor = null;
            $this->availableFieldsFailureMessage = null;
            $this->availableFieldsCheckedAt = null;
            $this->availableFieldsFieldCount = null;

            return;
        }

        $uiState = app(ConnectorAccountUiState::class);
        $activeRun = $uiState->activeDiscoveryRun($account);

        $this->availableFieldsHasActiveRefresh = $activeRun !== null;
        $this->availableFieldsRefreshingLabel = $uiState->availableFieldsRefreshingLabel($activeRun);
        $this->availableFieldsRefreshingColor = $uiState->discoveryRuntimeStatusColor($activeRun);
        $this->availableFieldsNeverChecked = $account->last_discovery_at === null && $activeRun === null;

        $presentationAccount = ConnectorAccountResource::loadAccountPresentationRelations($account);
        $latestRun = $presentationAccount->relationLoaded('latestPresentationDiscoveryRun')
            ? $presentationAccount->getRelation('latestPresentationDiscoveryRun')
            : null;
        $latestSuccessfulRun = $presentationAccount->relationLoaded('latestSuccessfulPresentationDiscoveryRun')
            ? $presentationAccount->getRelation('latestSuccessfulPresentationDiscoveryRun')
            : null;

        $this->availableFieldsCheckedAt = $uiState->availableFieldsCheckedAt($account, $latestRun);
        $this->availableFieldsFieldCount = $uiState->availableFieldsFieldCount($account, $latestRun, $latestSuccessfulRun);
        $this->availableFieldsFailureMessage = $uiState->availableFieldsFailureMessage($latestRun);
    }

    protected function refreshDisplayRows(?FieldMappingReadModel $readModel = null): void
    {
        if ($readModel === null) {
            $user = Auth::user();
            abort_unless($user instanceof User, 403);

            $workspace = $this->resolveMappingWorkspace();

            try {
                $readModel = app(FieldMappingAuthorizationService::class)->projectReadModel(
                    $user,
                    $workspace->id,
                    $this->accountId,
                    $this->configurationId,
                );
            } catch (SyncConfigurationNotFoundException) {
                abort(404);
            }
        }

        $presenter = app(SyncFieldMappingRowPresenter::class);
        $labelsByKey = $this->externalLabelsByKey($readModel);
        $mappingIds = [];

        foreach ($readModel->internalRows as $row) {
            if ($row->fieldMappingId !== null) {
                $mappingIds[] = $row->fieldMappingId;
            }
        }

        $mappingsById = $mappingIds === []
            ? collect()
            : FieldMapping::withoutWorkspaceScope()
                ->whereIn('id', $mappingIds)
                ->with('fieldBinding.fieldDefinition')
                ->get()
                ->keyBy('id');

        $units = app(ChannelUnitService::class)->expectedOf($this->accountId, $mappingsById->values());
        $eligibilityResolver = app(FieldOptionMappingEligibilityResolver::class);

        $this->fieldIds = FieldBinding::query()->whereIn('id', array_column($readModel->internalRows, 'fieldBindingId'))->pluck('field_definition_id', 'id')->all();
        $rows = [];

        foreach ($readModel->internalRows as $row) {
            if (! $this->matchesSetFilter($row)) {
                continue;
            }

            $semanticState = $presenter->semanticState($row, $readModel->discoveryAvailable);

            if (! $this->matchesStatusFilter($semanticState)) {
                continue;
            }

            if (! $this->matchesSearch($row, $presenter, $readModel->discoveryAvailable, $labelsByKey)) {
                continue;
            }

            $mapping = $row->fieldMappingId !== null
                ? $mappingsById->get($row->fieldMappingId)
                : null;

            $rows[] = $this->serializeRow(
                $row,
                $semanticState,
                $presenter,
                $readModel->discoveryAvailable,
                $labelsByKey,
                $mapping,
                $mapping !== null && $eligibilityResolver->isEligibleMapping($mapping),
                $mapping === null ? null : $units[$mapping->id],
            );
        }

        $this->displayRows = $rows;
        $this->progressSummary = $this->buildProgressSummary($readModel);
        $this->attributeSetEffectiveSummary = $this->buildAttributeSetEffectiveSummary($readModel);
    }

    /**
     * @return array<string, string>
     */
    protected function buildExternalFieldOptions(FieldMappingReadModel $readModel): array
    {
        $options = [];

        foreach ($readModel->discoveredExternalChoices as $choice) {
            $options[$choice->externalFieldKey] = $this->formatExternalChoiceLabel($choice);
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    protected function externalLabelsByKey(FieldMappingReadModel $readModel): array
    {
        $labels = [];

        foreach ($readModel->discoveredExternalChoices as $choice) {
            $labels[$choice->externalFieldKey] = $this->formatExternalChoiceLabel($choice);
        }

        return $labels;
    }

    protected function formatExternalChoiceLabel(DiscoveredExternalFieldChoice $choice): string
    {
        if ($choice->externalLabel !== '') {
            return $choice->externalLabel;
        }

        return $choice->externalFieldKey;
    }

    protected function buildAvailableFieldsUrl(Workspace $workspace): ?string
    {
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($this->accountId)
            ->first();

        if ($account === null) {
            return null;
        }

        $snapshot = app(AuthoritativeConnectorSchemaSnapshotResolver::class)->resolveSnapshot($account);

        if ($snapshot === null) {
            return null;
        }

        return ConnectorAccountResource::getUrl('view-snapshot', [
            'record' => $this->accountId,
            'snapshot' => $snapshot->id,
            'configuration' => $this->configurationId,
        ]);
    }

    protected function buildProgressSummary(FieldMappingReadModel $readModel): string
    {
        $presenter = app(SyncFieldMappingRowPresenter::class);
        $mapped = 0;
        $total = count($readModel->internalRows);

        foreach ($readModel->internalRows as $row) {
            if ($presenter->semanticState($row, $readModel->discoveryAvailable) === SyncFieldMappingRowState::MAPPED) {
                $mapped++;
            }
        }

        return __('sync_mappings.progress_summary', [
            'mapped' => $mapped,
            'total' => $total,
        ]);
    }

    protected function matchesSetFilter(FieldMappingInternalRow $row): bool
    {
        $filter = $this->setFilter ?? 'all';

        return match ($filter) {
            'global' => $row->adobeProductAttributeSetId === null,
            'all' => true,
            default => $row->adobeProductAttributeSetId === $filter,
        };
    }

    /**
     * @param  array<string, string>  $labelsByKey
     * @return array<string, mixed>
     */
    protected function serializeRow(
        FieldMappingInternalRow $row,
        string $semanticState,
        SyncFieldMappingRowPresenter $presenter,
        bool $discoveryAvailable,
        array $labelsByKey,
        ?FieldMapping $mapping = null,
        bool $optionMappingEligible = false,
        ?string $expectedUnit = null,
    ): array {
        $externalKey = $row->existingExternalFieldKey
            ?? ($discoveryAvailable ? $row->suggestedExternalFieldKey : null);

        $optionMappingUrl = null;

        if ($mapping !== null && $optionMappingEligible) {
            $optionMappingUrl = ManageSyncFieldOptionMappings::getUrl([
                'account' => $this->accountId,
                'configuration' => $this->configurationId,
                'mapping' => $mapping->id,
            ]);
        }

        $scopeLabel = $row->adobeProductAttributeSetId === null
            ? __('sync_mappings.scope.global')
            : ($row->attributeSetLabel ?? __('sync_mappings.scope.set'));

        return [
            'mapping_id' => $row->fieldMappingId,
            'field_binding_id' => $row->fieldBindingId,
            'adobe_product_attribute_set_id' => $row->adobeProductAttributeSetId,
            'scope_label' => $scopeLabel,
            'internal_label' => $row->label,
            'field_id' => $mapping?->fieldBinding?->field_definition_id ?? $this->fieldIds[$row->fieldBindingId] ?? null,
            'unit' => $this->unitLabel($mapping, $expectedUnit),
            'external_key' => $externalKey,
            'external_label' => $presenter->effectiveExternalLabel($row, $discoveryAvailable, $labelsByKey),
            'semantic_state' => $semanticState,
            'existing_external_field_key' => $row->existingExternalFieldKey,
            'suggested_external_field_key' => $row->suggestedExternalFieldKey,
            'status_label' => __("sync_mappings.status.{$semanticState}"),
            'status_icon' => match ($semanticState) {
                SyncFieldMappingRowState::MAPPED => 'check',
                SyncFieldMappingRowState::NEEDS_ATTENTION => 'warning',
                default => null,
            },
            'option_mapping_url' => $optionMappingUrl,
            'option_mapping_count' => $row->optionMappingCount,
            'attention_reason_label' => $row->attentionReason !== null
                ? __("sync_mappings.attention.{$row->attentionReason}")
                : null,
        ];
    }

    /** «см → мм», «см», or nothing for what is not a number. */
    private function unitLabel(?FieldMapping $mapping, ?string $expectedUnit): ?string
    {
        $from = $mapping?->fieldBinding?->fieldDefinition?->measureUnit();
        $to = $mapping?->conversionTo($expectedUnit)['to'] ?? null;
        if ($from === null) {
            return $to === null ? null : '? → '.MeasureUnits::symbol($to, app()->getLocale());
        }
        $symbol = static fn (string $unit): string => MeasureUnits::symbol($unit, app()->getLocale());

        return $symbol($from).($to === null ? '' : ' → '.$symbol($to));
    }

    protected function matchesStatusFilter(string $semanticState): bool
    {
        return match ($this->statusFilter) {
            'needs_attention' => $semanticState === SyncFieldMappingRowState::NEEDS_ATTENTION,
            'mapped' => $semanticState === SyncFieldMappingRowState::MAPPED,
            'unmapped' => in_array($semanticState, [
                SyncFieldMappingRowState::UNMAPPED,
                SyncFieldMappingRowState::SUGGESTED,
            ], true),
            default => true,
        };
    }

    /**
     * @param  array<string, string>  $labelsByKey
     */
    protected function matchesSearch(
        FieldMappingInternalRow $row,
        SyncFieldMappingRowPresenter $presenter,
        bool $discoveryAvailable,
        array $labelsByKey,
    ): bool {
        $needle = mb_strtolower(trim((string) $this->search));

        if ($needle === '') {
            return true;
        }

        $externalLabel = $presenter->effectiveExternalLabel($row, $discoveryAvailable, $labelsByKey) ?? '';

        return str_contains(mb_strtolower($row->label), $needle)
            || str_contains(mb_strtolower($externalLabel), $needle)
            || str_contains(mb_strtolower((string) $row->existingExternalFieldKey), $needle)
            || str_contains(mb_strtolower((string) $row->suggestedExternalFieldKey), $needle);
    }

    protected function resolveAccount(string $accountId, Workspace $workspace): ConnectorAccount
    {
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->whereKey($accountId)
            ->with('connectorDefinition:id,name,code')
            ->first();

        if ($account === null) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return app(ConnectorAccountCapabilityPresentation::class)->sanitizeRecord($account, $user, $workspace);
    }

    protected function workspaceAllowsMutation(User $user, Workspace $workspace): bool
    {
        return app(WorkspaceAuthorization::class)->allows(
            $user,
            $workspace,
            WorkspacePermissions::MANAGE_SYNC_MAPPINGS,
        );
    }

    protected function syncConfigurationBelongsToAccount(
        Workspace $workspace,
        ConnectorAccount $account,
        string $configurationId,
    ): bool {
        return SyncConfiguration::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $account->id)
            ->whereKey($configurationId)
            ->exists();
    }

    protected function materializeSetFieldsPreviewDescription(AdobeProductAttributeSetMaterializationResult $result): Htmlable
    {
        $lines = [
            __('sync_mappings.magento_sets.materialize_preview_fields', [
                'count' => $result->definitionsCreated,
            ]),
            __('sync_mappings.magento_sets.materialize_preview_mappings', ['count' => $result->mappingsCreated]),
            __('sync_mappings.magento_sets.materialize_preview_options', ['count' => $result->optionMappingsCreated]),
            __('sync_mappings.magento_sets.materialize_preview_existing', ['count' => $result->existingTotal()]),
            __('sync_mappings.magento_sets.materialize_preview_skipped', ['count' => $result->skipped]),
            __('sync_mappings.magento_sets.materialize_preview_skip_reasons', [
                'system' => $result->systemSkipCount(),
                'unsupported' => $result->unsupportedTypeSkipCount(),
                'conflict' => $result->conflictSkipCount(),
            ]),
            __('sync_mappings.magento_sets.materialize_preview_footer'),
        ];

        return new HtmlString(
            implode('<br>', array_map(static fn (string $line): string => e($line), $lines)),
        );
    }

    protected function notifyMappingFailure(FieldMappingConflictException|FieldMappingValidationException $exception): void
    {
        $presenter = app(FieldMappingSafeMessagePresenter::class);
        $presenter->report($exception);

        Notification::make()
            ->title(__('sync_mappings.notifications.failed'))
            ->body($presenter->present($exception))
            ->danger()
            ->send();
    }
}
