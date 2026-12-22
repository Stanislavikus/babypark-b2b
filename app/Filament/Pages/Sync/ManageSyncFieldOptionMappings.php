<?php

namespace App\Filament\Pages\Sync;

use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\AdobeBrandOptionCreationService;
use App\Services\Sync\FieldOptionMappingAuthorizationService;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Connectors\AdobePaaS\AdobeFieldOptionMappingOptionContext;
use App\Support\Connectors\ConnectorAccountCapabilityPresentation;
use App\Support\Connectors\ConnectorAuthorization;
use App\Support\Sync\Exceptions\FieldMappingValidationException;
use App\Support\Sync\Exceptions\FieldOptionMappingConflictException;
use App\Support\Sync\Exceptions\FieldOptionMappingStaleMutationException;
use App\Support\Sync\Exceptions\SyncConfigurationNotFoundException;
use App\Support\Sync\FieldOptionMappingPresentation\FieldOptionMappingSafeMessagePresenter;
use App\Support\Sync\FieldOptionMappingReadModel\FieldOptionMappingNormalRow;
use App\Support\Sync\FieldOptionMappingReadModel\FieldOptionMappingReadModel;
use App\Support\Sync\FieldOptionMappingReadModel\FieldOptionMappingRowState;
use App\Support\Workspace\Rbac\Concerns\RequiresFreshWorkspaceMappingPermission;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class ManageSyncFieldOptionMappings extends Page implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use RequiresFreshWorkspaceMappingPermission;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'sync-mappings/{account}/{configuration}/{mapping}/options';

    protected string $view = 'filament.pages.sync.manage-sync-field-option-mappings';

    #[Locked]
    public string $accountId;

    #[Locked]
    public string $configurationId;

    #[Locked]
    public string $fieldMappingId;

    public string $platformName = '';

    public string $accountName = '';

    public string $internalFieldLabel = '';

    public string $externalFieldLabel = '';

    public ?string $mappingScopeLabel = null;

    public bool $canMutate = false;

    public bool $externalChoicesResolvable = false;

    public bool $canCreateBrandOptions = false;

    #[Url(as: 'search')]
    public ?string $search = '';

    #[Url(as: 'status')]
    public ?string $statusFilter = 'all';

    /** @var array<string, string>|null */
    public ?array $changeMappingDialogOptionChoices = null;

    /** @var array<string, array{internal_label: string, external_value: string, external_label: string}>|null */
    private ?array $exactMatchesCache = null;

    /** @var array<string, array{name: string, products: int}>|null */
    private ?array $missingBrandsCache = null;

    /** @var list<array<string, mixed>> */
    public array $displayRows = [];

    /** @var list<array<string, mixed>> */
    public array $staleRows = [];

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
        return __('sync_option_mappings.title');
    }

    public function mount(string $account, string $configuration, string $mapping): void
    {
        $workspace = $this->resolveMappingWorkspace();
        $resolvedAccount = $this->resolveAccount($account, $workspace);

        $this->accountId = (string) $resolvedAccount->getKey();

        if (! $this->syncConfigurationBelongsToAccount($workspace, $resolvedAccount, $configuration)) {
            abort(404);
        }

        $this->configurationId = $configuration;

        if (! $this->fieldMappingBelongsToConfiguration($workspace, $configuration, $mapping)) {
            abort(404);
        }

        $this->fieldMappingId = $mapping;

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

    public function confirmMapping(string $internalOptionKey, string $externalOptionValue): void
    {
        if (! $this->canMutate || ! $this->externalChoicesResolvable) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            app(FieldOptionMappingAuthorizationService::class)->confirm(
                $user,
                $this->resolveMappingWorkspace()->id,
                $this->accountId,
                $this->configurationId,
                $this->fieldMappingId,
                $internalOptionKey,
                $externalOptionValue,
            );

            Notification::make()
                ->title(__('sync_option_mappings.notifications.confirmed'))
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (FieldOptionMappingConflictException|FieldMappingValidationException|FieldOptionMappingStaleMutationException $exception) {
            $this->notifyFailure($exception);
        }

        $this->refreshReadModel();
    }

    public function removeMapping(string $internalOptionKey, string $externalOptionValue): void
    {
        if (! $this->canMutate) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            app(FieldOptionMappingAuthorizationService::class)->remove(
                $user,
                $this->resolveMappingWorkspace()->id,
                $this->accountId,
                $this->configurationId,
                $this->fieldMappingId,
                $internalOptionKey,
                $externalOptionValue,
            );

            Notification::make()
                ->title(__('sync_option_mappings.notifications.removed'))
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (FieldOptionMappingConflictException|FieldMappingValidationException|FieldOptionMappingStaleMutationException $exception) {
            $this->notifyFailure($exception);
        }

        $this->refreshReadModel();
    }

    public function removeStaleCorrespondence(string $fieldOptionMappingId): void
    {
        if (! $this->canMutate) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            app(FieldOptionMappingAuthorizationService::class)->removeStale(
                $user,
                $this->resolveMappingWorkspace()->id,
                $this->accountId,
                $this->configurationId,
                $this->fieldMappingId,
                $fieldOptionMappingId,
            );

            Notification::make()
                ->title(__('sync_option_mappings.notifications.removed'))
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (FieldOptionMappingConflictException|FieldMappingValidationException|FieldOptionMappingStaleMutationException $exception) {
            $this->notifyFailure($exception);
        }

        $this->refreshReadModel();
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('confirmExactMatches')
                ->label(__('sync_option_mappings.exact.label'))
                ->icon('heroicon-o-check-circle')
                ->visible(fn (): bool => $this->canMutate && $this->externalChoicesResolvable)
                ->modalHeading(__('sync_option_mappings.exact.heading'))
                ->modalDescription(__('sync_option_mappings.exact.description'))
                ->modalSubmitActionLabel(__('sync_option_mappings.exact.submit'))
                ->fillForm(fn (): array => ['internal_option_keys' => array_keys($this->exactMatches())])
                ->schema([
                    CheckboxList::make('internal_option_keys')
                        ->label(__('sync_option_mappings.exact.field'))
                        ->options(fn (): array => array_map(
                            static fn (array $match): string => $match['internal_label'].' → '.$match['external_label'],
                            $this->exactMatches(),
                        ))
                        ->helperText(fn (): ?string => $this->exactMatches() === []
                            ? __('sync_option_mappings.exact.none')
                            : null)
                        ->bulkToggleable()
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $this->confirmExactMatches(array_map(strval(...), $data['internal_option_keys'] ?? []));
                }),
            Action::make('createMissingBrands')
                ->label(__('sync_option_mappings.create_brands.label', ['platform' => $this->platformName]))
                ->icon('heroicon-o-plus-circle')
                ->visible(fn (): bool => $this->canMutate && $this->canCreateBrandOptions)
                ->modalHeading(__('sync_option_mappings.create_brands.heading', ['platform' => $this->platformName]))
                ->modalDescription(__('sync_option_mappings.create_brands.description', ['field' => $this->externalFieldLabel]))
                ->modalSubmitActionLabel(__('sync_option_mappings.create_brands.submit'))
                ->fillForm(fn (): array => ['brand_ids' => $this->suggestedBrandIds()])
                ->schema([
                    CheckboxList::make('brand_ids')
                        ->label(__('sync_option_mappings.create_brands.field'))
                        ->options(fn (): array => array_map(
                            static fn (array $brand): string => $brand['name'],
                            $this->missingBrands(),
                        ))
                        ->descriptions(fn (): array => array_map(
                            static fn (array $brand): string => __('sync_option_mappings.create_brands.products', ['count' => $brand['products']]),
                            $this->missingBrands(),
                        ))
                        ->helperText(fn (): ?string => $this->missingBrands() === []
                            ? __('sync_option_mappings.create_brands.none')
                            : null)
                        ->bulkToggleable()
                        ->maxItems(AdobeBrandOptionCreationService::MAX_BRANDS)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $this->createMissingBrands(array_map(strval(...), $data['brand_ids'] ?? []));
                }),
        ];
    }

    /** @return list<string> Brands that have products, within the limit of one request */
    private function suggestedBrandIds(): array
    {
        $used = array_filter($this->missingBrands(), static fn (array $brand): bool => $brand['products'] > 0);

        return array_slice(array_keys($used), 0, AdobeBrandOptionCreationService::MAX_BRANDS);
    }

    /** @return array<string, array{name: string, products: int}> */
    private function missingBrands(): array
    {
        if ($this->missingBrandsCache !== null) {
            return $this->missingBrandsCache;
        }

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $readModel = app(FieldOptionMappingAuthorizationService::class)->projectReadModel(
            $user,
            $this->resolveMappingWorkspace()->id,
            $this->accountId,
            $this->configurationId,
            $this->fieldMappingId,
        );

        return $this->missingBrandsCache = app(AdobeBrandOptionCreationService::class)->missingBrands(
            $this->fieldMapping(),
            array_map(static fn ($choice): string => $choice->presentationLabel(), $readModel->externalChoices),
        );
    }

    /** @param  list<string>  $brandIds */
    private function createMissingBrands(array $brandIds): void
    {
        abort_unless($this->canMutate && $this->canCreateBrandOptions, 403);

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workspace = $this->resolveMappingWorkspace();

        try {
            $result = app(AdobeBrandOptionCreationService::class)->create(
                $user,
                $workspace,
                $this->resolveAccount($this->accountId, $workspace),
                $this->fieldMapping(),
                $brandIds,
            );
        } catch (AuthorizationException) {
            abort(403);
        }

        $lines = [];

        if ($result->found !== []) {
            $lines[] = __('sync_option_mappings.create_brands.found', ['names' => implode(', ', $result->found)]);
        }

        foreach ($result->refused as $name => $reason) {
            $lines[] = __('sync_option_mappings.create_brands.refused.'.$reason, ['name' => $name]);
        }

        if ($result->mapped > 0) {
            $lines[] = __('sync_option_mappings.create_brands.next_step');
        }

        $notification = Notification::make()
            ->title(__('sync_option_mappings.create_brands.done', ['count' => count($result->created)]))
            ->body(implode(' ', array_map(e(...), $lines)));
        $result->refused === [] ? $notification->success() : $notification->warning()->persistent();
        $notification->send();

        $this->missingBrandsCache = null;
        $this->exactMatchesCache = null;
        $this->refreshReadModel();
    }

    private function fieldMapping(): FieldMapping
    {
        return FieldMapping::withoutWorkspaceScope()
            ->where('workspace_id', $this->resolveMappingWorkspace()->id)
            ->where('sync_configuration_id', $this->configurationId)
            ->whereKey($this->fieldMappingId)
            ->firstOrFail();
    }

    /** @param  list<string>  $internalOptionKeys */
    private function confirmExactMatches(array $internalOptionKeys): void
    {
        abort_unless($this->canMutate && $this->externalChoicesResolvable, 403);

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $matches = $this->exactMatches();
        $confirmed = 0;

        try {
            foreach ($internalOptionKeys as $internalOptionKey) {
                if (! isset($matches[$internalOptionKey])) {
                    continue;
                }

                app(FieldOptionMappingAuthorizationService::class)->confirm(
                    $user,
                    $this->resolveMappingWorkspace()->id,
                    $this->accountId,
                    $this->configurationId,
                    $this->fieldMappingId,
                    $internalOptionKey,
                    $matches[$internalOptionKey]['external_value'],
                );
                $confirmed++;
            }

            Notification::make()
                ->title(__('sync_option_mappings.exact.done', ['count' => $confirmed]))
                ->success()
                ->send();
        } catch (AuthorizationException) {
            abort(403);
        } catch (FieldOptionMappingConflictException|FieldMappingValidationException|FieldOptionMappingStaleMutationException $exception) {
            $this->notifyFailure($exception);
        }

        $this->refreshReadModel();
    }

    /**
     * Unmapped values whose label equals exactly one channel label. Only offered: the merchant confirms.
     *
     * @return array<string, array{internal_label: string, external_value: string, external_label: string}>
     */
    private function exactMatches(): array
    {
        return $this->exactMatchesCache ??= $this->resolveExactMatches();
    }

    /** @return array<string, array{internal_label: string, external_value: string, external_label: string}> */
    private function resolveExactMatches(): array
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $readModel = app(FieldOptionMappingAuthorizationService::class)->projectReadModel(
            $user,
            $this->resolveMappingWorkspace()->id,
            $this->accountId,
            $this->configurationId,
            $this->fieldMappingId,
        );
        $external = [];
        $internal = [];

        foreach ($readModel->externalChoices as $choice) {
            $external[mb_strtolower(trim($choice->presentationLabel()))][] = $choice;
        }

        foreach ($readModel->normalRows as $row) {
            $internal[mb_strtolower(trim($row->internalLabel))][] = $row;
        }

        $matches = [];

        foreach ($internal as $label => $rows) {
            if (count($rows) !== 1
                || count($external[$label] ?? []) !== 1
                || $rows[0]->semanticState !== FieldOptionMappingRowState::UNMAPPED) {
                continue;
            }

            $matches[$rows[0]->internalOptionKey] = [
                'internal_label' => $rows[0]->internalLabel,
                'external_value' => (string) $external[$label][0]->value,
                'external_label' => $external[$label][0]->presentationLabel(),
            ];
        }

        return $matches;
    }

    public function changeMappingAction(): Action
    {
        return Action::make('changeMapping')
            ->modalHeading(__('sync_option_mappings.actions.change_heading'))
            ->mountUsing(function (): void {
                $this->changeMappingDialogOptionChoices = null;
            })
            ->fillForm(function (array $arguments): array {
                $internalOptionKey = (string) ($arguments['internalOptionKey'] ?? '');
                $currentExternalOptionValue = (string) ($arguments['externalOptionValue'] ?? '');

                if ($currentExternalOptionValue !== '') {
                    $prefill = $currentExternalOptionValue;
                } else {
                    $suggestedExternalOptionValue = $this->suggestedExternalOptionValue($internalOptionKey);
                    $labelMatchedExternalOptionValue = $suggestedExternalOptionValue === null
                        ? $this->externalOptionValueMatchingInternalLabel($internalOptionKey)
                        : null;
                    $prefill = $suggestedExternalOptionValue
                        ?? $labelMatchedExternalOptionValue;
                }

                return [
                    'external_option_value' => $prefill !== '' ? $prefill : null,
                ];
            })
            ->schema([
                Select::make('external_option_value')
                    ->label($this->platformName)
                    ->searchable()
                    ->options(function (): array {
                        if ($this->changeMappingDialogOptionChoices === null) {
                            $this->changeMappingDialogOptionChoices = $this->initialExternalOptionChoices();
                        }

                        return $this->changeMappingDialogOptionChoices;
                    })
                    ->getSearchResultsUsing(fn (?string $search): array => $this->searchExternalOptionChoices($search ?? ''))
                    ->getOptionLabelUsing(fn (?string $value): ?string => $value === null || $value === ''
                        ? null
                        : $this->externalOptionLabel($value))
                    ->required(),
            ])
            ->after(function (): void {
                $this->changeMappingDialogOptionChoices = null;
            })
            ->action(function (array $data, array $arguments): void {
                if (! $this->canMutate || ! $this->externalChoicesResolvable) {
                    abort(403);
                }

                $user = Auth::user();
                abort_unless($user instanceof User, 403);

                $internalOptionKey = $arguments['internalOptionKey'] ?? '';
                $currentExternalOptionValue = $arguments['externalOptionValue'] ?? '';
                $newExternalOptionValue = $data['external_option_value'] ?? '';

                try {
                    if ($currentExternalOptionValue === '') {
                        app(FieldOptionMappingAuthorizationService::class)->confirm(
                            $user,
                            $this->resolveMappingWorkspace()->id,
                            $this->accountId,
                            $this->configurationId,
                            $this->fieldMappingId,
                            $internalOptionKey,
                            $newExternalOptionValue,
                        );
                    } else {
                        app(FieldOptionMappingAuthorizationService::class)->replace(
                            $user,
                            $this->resolveMappingWorkspace()->id,
                            $this->accountId,
                            $this->configurationId,
                            $this->fieldMappingId,
                            $internalOptionKey,
                            $currentExternalOptionValue,
                            newExternalOptionValue: $newExternalOptionValue,
                        );
                    }

                    Notification::make()
                        ->title(__('sync_option_mappings.notifications.changed'))
                        ->success()
                        ->send();
                } catch (AuthorizationException) {
                    abort(403);
                } catch (FieldOptionMappingConflictException|FieldMappingValidationException|FieldOptionMappingStaleMutationException $exception) {
                    $this->notifyFailure($exception);
                }

                $this->refreshReadModel();
            });
    }

    private function suggestedExternalOptionValue(string $internalOptionKey): ?string
    {
        if ($internalOptionKey === '') {
            return null;
        }

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            $readModel = app(FieldOptionMappingAuthorizationService::class)->projectReadModel(
                $user,
                $this->resolveMappingWorkspace()->id,
                $this->accountId,
                $this->configurationId,
                $this->fieldMappingId,
            );
        } catch (SyncConfigurationNotFoundException) {
            abort(404);
        }

        foreach ($readModel->normalRows as $row) {
            if ($row->internalOptionKey === $internalOptionKey
                && $row->semanticState === FieldOptionMappingRowState::UNMAPPED
                && $row->existingExternalOptionValue === null) {
                return $row->externalOptionValue;
            }
        }

        return null;
    }

    protected function refreshReadModel(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workspace = $this->resolveMappingWorkspace();

        $this->canMutate = $this->workspaceAllowsMutation($user, $workspace);

        try {
            $readModel = app(FieldOptionMappingAuthorizationService::class)->projectReadModel(
                $user,
                $workspace->id,
                $this->accountId,
                $this->configurationId,
                $this->fieldMappingId,
            );
        } catch (SyncConfigurationNotFoundException) {
            abort(404);
        }

        if (! $readModel->eligible) {
            abort(404);
        }

        $this->platformName = $readModel->platformName;
        $this->accountName = $readModel->accountName;
        $this->internalFieldLabel = $readModel->internalFieldLabel;
        $this->externalFieldLabel = $readModel->externalFieldLabel;
        $this->externalChoicesResolvable = $readModel->externalChoicesResolvable;
        $this->mappingScopeLabel = $this->resolveMappingScopeLabel();
        $this->canCreateBrandOptions = app(AdobeBrandOptionCreationService::class)->canCreate(
            $user,
            $workspace,
            $this->resolveAccount($this->accountId, $workspace),
            $this->fieldMapping(),
        );

        $this->refreshDisplayRows($readModel);
    }

    protected function resolveMappingScopeLabel(): ?string
    {
        $mapping = FieldMapping::withoutWorkspaceScope()
            ->with('adobeProductAttributeSet')
            ->find($this->fieldMappingId);

        if ($mapping === null) {
            return null;
        }

        if ($mapping->adobe_product_attribute_set_id === null) {
            return __('sync_mappings.scope.global');
        }

        $setName = $mapping->adobeProductAttributeSet?->name;

        return $setName !== null && $setName !== ''
            ? $setName
            : __('sync_mappings.scope.set');
    }

    protected function refreshDisplayRows(?FieldOptionMappingReadModel $readModel = null): void
    {
        if ($readModel === null) {
            $user = Auth::user();
            abort_unless($user instanceof User, 403);

            $workspace = $this->resolveMappingWorkspace();

            try {
                $readModel = app(FieldOptionMappingAuthorizationService::class)->projectReadModel(
                    $user,
                    $workspace->id,
                    $this->accountId,
                    $this->configurationId,
                    $this->fieldMappingId,
                );
            } catch (SyncConfigurationNotFoundException) {
                abort(404);
            }
        }

        $rows = [];

        foreach ($readModel->normalRows as $row) {
            if (! $this->matchesStatusFilter($row)) {
                continue;
            }

            if (! $this->matchesSearch($row)) {
                continue;
            }

            $rows[] = $this->serializeNormalRow($row);
        }

        usort(
            $rows,
            fn (array $left, array $right): int => $this->compareRowsByAttention($left, $right),
        );

        $this->displayRows = $rows;
        $this->staleRows = array_map(
            fn ($row): array => [
                'field_option_mapping_id' => $row->fieldOptionMappingId,
                'external_label' => $row->externalLabel ?? __('sync_option_mappings.external_value_unavailable'),
                'status_label' => __('sync_option_mappings.status.stale_correspondence'),
                'internal_unavailable_label' => __('sync_option_mappings.stale.internal_unavailable'),
            ],
            $readModel->staleCorrespondenceRows,
        );
    }

    /**
     * @return array<string, string>
     */
    protected function initialExternalOptionChoices(): array
    {
        $choices = $this->searchExternalOptionChoices('');

        if ($choices === []) {
            return [];
        }

        return array_slice($choices, 0, 50, true);
    }

    protected function externalOptionValueMatchingInternalLabel(string $internalOptionKey): ?string
    {
        if ($internalOptionKey === '') {
            return null;
        }

        $user = Auth::user();

        if (! $user instanceof User) {
            return null;
        }

        try {
            $readModel = app(FieldOptionMappingAuthorizationService::class)->projectReadModel(
                $user,
                $this->resolveMappingWorkspace()->id,
                $this->accountId,
                $this->configurationId,
                $this->fieldMappingId,
            );
        } catch (SyncConfigurationNotFoundException) {
            return null;
        }

        $internalLabel = null;

        foreach ($readModel->normalRows as $row) {
            if ($row->internalOptionKey === $internalOptionKey) {
                $internalLabel = $row->internalLabel;
                break;
            }
        }

        if ($internalLabel === null || $internalLabel === '') {
            return null;
        }

        $needle = mb_strtolower($internalLabel);

        foreach ($this->searchExternalOptionChoices('') as $value => $label) {
            if (mb_strtolower($label) === $needle) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    protected function searchExternalOptionChoices(string $search): array
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            return app(FieldOptionMappingAuthorizationService::class)->searchExternalOptionChoices(
                $user,
                $this->resolveMappingWorkspace()->id,
                $this->accountId,
                $this->configurationId,
                $this->fieldMappingId,
                $search,
            );
        } catch (AuthorizationException) {
            abort(403);
        }
    }

    protected function externalOptionLabel(string $value): ?string
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            return app(FieldOptionMappingAuthorizationService::class)->externalOptionLabel(
                $user,
                $this->resolveMappingWorkspace()->id,
                $this->accountId,
                $this->configurationId,
                $this->fieldMappingId,
                $value,
            );
        } catch (AuthorizationException) {
            abort(403);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function serializeNormalRow(FieldOptionMappingNormalRow $row): array
    {
        return [
            'internal_option_key' => $row->internalOptionKey,
            'internal_label' => $row->internalLabel,
            'external_label' => $row->externalLabel ?? __('sync_option_mappings.external_field_empty'),
            'semantic_state' => $row->semanticState,
            'existing_external_option_value' => $row->existingExternalOptionValue,
            'suggested_external_option_value' => $row->semanticState === FieldOptionMappingRowState::UNMAPPED
                ? $row->externalOptionValue
                : null,
            'is_suggested' => $row->semanticState === FieldOptionMappingRowState::UNMAPPED
                && $row->externalOptionValue !== null,
            'status_label' => __("sync_option_mappings.status.{$row->semanticState}"),
            'status_icon' => match ($row->semanticState) {
                FieldOptionMappingRowState::MAPPED => 'check',
                FieldOptionMappingRowState::EXTERNAL_VALUE_UNAVAILABLE => 'warning',
                FieldOptionMappingRowState::EXTERNAL_VALUE_VERIFICATION_FAILED => 'warning',
                default => null,
            },
        ];
    }

    protected function matchesStatusFilter(FieldOptionMappingNormalRow $row): bool
    {
        return match ($this->statusFilter) {
            'needs_attention' => in_array($row->semanticState, [
                FieldOptionMappingRowState::UNMAPPED,
                FieldOptionMappingRowState::EXTERNAL_VALUE_UNAVAILABLE,
                FieldOptionMappingRowState::EXTERNAL_VALUE_VERIFICATION_FAILED,
            ], true),
            'mapped' => $row->semanticState === FieldOptionMappingRowState::MAPPED,
            'unmapped' => $row->semanticState === FieldOptionMappingRowState::UNMAPPED,
            default => true,
        };
    }

    protected function matchesSearch(FieldOptionMappingNormalRow $row): bool
    {
        $needle = mb_strtolower(trim((string) $this->search));

        if ($needle === '') {
            return true;
        }

        return str_contains(mb_strtolower($row->internalLabel), $needle)
            || str_contains(mb_strtolower((string) $row->externalLabel), $needle);
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    protected function compareRowsByAttention(array $left, array $right): int
    {
        $priority = [
            FieldOptionMappingRowState::EXTERNAL_VALUE_UNAVAILABLE => 0,
            FieldOptionMappingRowState::UNMAPPED => 1,
            FieldOptionMappingRowState::MAPPED => 2,
        ];

        $leftPriority = $priority[$left['semantic_state']] ?? 99;
        $rightPriority = $priority[$right['semantic_state']] ?? 99;

        if ($leftPriority !== $rightPriority) {
            return $leftPriority <=> $rightPriority;
        }

        return strcmp((string) $left['internal_label'], (string) $right['internal_label']);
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

    protected function fieldMappingBelongsToConfiguration(
        Workspace $workspace,
        string $configurationId,
        string $fieldMappingId,
    ): bool {
        return FieldMapping::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('sync_configuration_id', $configurationId)
            ->whereKey($fieldMappingId)
            ->exists();
    }

    protected function notifyFailure(
        FieldOptionMappingConflictException|FieldMappingValidationException|FieldOptionMappingStaleMutationException $exception,
    ): void {
        if ($exception instanceof FieldMappingValidationException && $exception->hasInvalidExternalOptionContext()) {
            app(AdobeFieldOptionMappingOptionContext::class)->invalidateCachedCatalogsForAccount(
                $this->resolveMappingWorkspace()->id,
                $this->accountId,
            );
        }

        $presenter = app(FieldOptionMappingSafeMessagePresenter::class);
        $presenter->report($exception);

        Notification::make()
            ->title(__('sync_option_mappings.notifications.failed'))
            ->body($presenter->present($exception))
            ->danger()
            ->send();
    }
}
