<?php

namespace App\Services\Sources\Odoo;

use App\Enums\ConnectorDefinitionStatus;
use App\Enums\ConnectorDirection;
use App\Enums\DataSourceType;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDefinition;
use App\Models\DataSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeValidationException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class OdooConnectionSetupService
{
    public function __construct(
        private readonly OdooDataSourceLocator $dataSourceLocator,
        private readonly OdooBaseUrlValidator $baseUrlValidator,
        private readonly OdooConnectionChecker $connectionChecker,
        private readonly OdooIntakeSinceService $intakeSinceService,
        private readonly OdooConnectorAccess $access,
        private readonly OdooSourceCursorResumeService $cursorResume,
    ) {}

    /**
     * @param  list<int>|null  $companyIds
     * @return array{data_source: DataSource, account: ConnectorAccount, check: OdooConnectionCheckResult, kept_previous: bool}
     */
    public function saveAndVerify(
        User $user,
        Workspace $workspace,
        string $displayName,
        string $baseUrl,
        ?string $apiKey,
        string $keyExpiresAt,
        ?string $odooDatabase = null,
        ?array $companyIds = null,
        ?string $existingAccountId = null,
    ): array {
        $this->access->assertCanManage($user, $workspace);

        if ($displayName === '') {
            throw new InvalidArgumentException(__('odoo.connection.validation.name_required'));
        }

        if ($keyExpiresAt === '') {
            throw new InvalidArgumentException(__('odoo.connection.validation.key_expires_required'));
        }

        $normalizedUrl = $this->baseUrlValidator->assertAcceptable($baseUrl);
        $expires = CarbonImmutable::parse($keyExpiresAt)->startOfDay();

        $definition = ConnectorDefinition::query()->firstOrCreate(
            ['code' => 'odoo'],
            [
                'name' => 'Odoo',
                'direction' => ConnectorDirection::Both,
                'status' => ConnectorDefinitionStatus::Draft,
            ],
        );

        $replacement = $this->checkReplacement(
            $workspace,
            $normalizedUrl,
            $apiKey,
            $odooDatabase,
            $existingAccountId,
        );

        if ($replacement !== null && $replacement['check']->status !== 'ok') {
            return $replacement;
        }

        $previousActive = null;

        $saved = DB::transaction(function () use (
            $workspace,
            $displayName,
            $normalizedUrl,
            $apiKey,
            $expires,
            $odooDatabase,
            $companyIds,
            $existingAccountId,
            $definition,
            &$previousActive,
        ): array {
            $account = $this->resolveAccount($workspace, $definition, $existingAccountId);
            $accountSettings = is_array($account->settings) ? $account->settings : [];
            $accountSettings['odoo_db'] = $odooDatabase !== null && $odooDatabase !== '' ? $odooDatabase : null;
            $accountSettings['key_expires_at'] = $expires->toDateString();
            if ($companyIds !== null) {
                $accountSettings['company_ids'] = $companyIds;
            }

            $account->fill([
                'name' => $displayName,
                'base_url' => $normalizedUrl,
                'auth_profile' => 'api_key',
                'settings' => $accountSettings,
                'is_enabled' => true,
            ]);

            if ($apiKey !== null && $apiKey !== '') {
                $account->credentials = ['api_key' => $apiKey];
            } elseif ($account->credentials === null) {
                throw new InvalidArgumentException(__('odoo.connection.validation.api_key_required'));
            }

            $account->save();

            $dataSource = $this->dataSourceLocator->findOrCreate($workspace, $displayName);
            $previousActive = $dataSource->exists ? $dataSource->is_active : false;

            $sourceSettings = is_array($dataSource->settings) ? $dataSource->settings : [];
            $sourceSettings['connector_account_id'] = (string) $account->id;

            if ($dataSource->type !== DataSourceType::Odoo) {
                throw new InvalidArgumentException('Invalid data source type.');
            }

            $dataSource->fill([
                'name' => $displayName,
                'settings' => $sourceSettings,
            ]);

            if (! $dataSource->exists || ! ($sourceSettings['reading_verified'] ?? false)) {
                $dataSource->is_active = false;
            }

            $dataSource->save();

            return [
                'data_source' => $dataSource->fresh(),
                'account' => $account->fresh(),
            ];
        });

        $check = $replacement['check'] ?? $this->connectionChecker->check($saved['account']);

        $dataSource = DB::transaction(function () use ($saved, $check, $previousActive): DataSource {
            $locked = DataSource::withoutWorkspaceScope()
                ->whereKey($saved['data_source']->id)
                ->lockForUpdate()
                ->firstOrFail();

            $sourceSettings = is_array($locked->settings) ? $locked->settings : [];
            $sourceSettings['last_connection_check_status'] = $check->status;
            $sourceSettings['last_connection_check_at'] = CarbonImmutable::now()->toIso8601String();
            $verified = $check->status === 'ok';
            $sourceSettings['reading_verified'] = $verified;

            $locked->settings = $sourceSettings;

            if ($verified) {
                if ($previousActive !== null && $previousActive === true) {
                    $locked->is_active = true;
                }
            } else {
                $locked->is_active = false;
            }

            $locked->save();

            return $locked->fresh();
        });

        if ($check->status === 'ok') {
            $this->cursorResume->resumeAllAfterSuccessfulAuth($dataSource);
        }

        return [
            'data_source' => $dataSource->fresh(),
            'account' => $saved['account']->fresh(),
            'check' => $check,
            'kept_previous' => false,
        ];
    }

    /**
     * A working connection is replaced only after Odoo accepts the new one. Until then nothing is
     * saved, so a key pasted into the wrong field cannot stop reading.
     *
     * @return array{data_source: DataSource, account: ConnectorAccount, check: OdooConnectionCheckResult, kept_previous: bool}|null
     */
    private function checkReplacement(
        Workspace $workspace,
        string $baseUrl,
        #[\SensitiveParameter] ?string $apiKey,
        ?string $odooDatabase,
        ?string $existingAccountId,
    ): ?array {
        if ($existingAccountId === null || $existingAccountId === '') {
            return null;
        }

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->whereKey($existingAccountId)
            ->where('workspace_id', $workspace->id)
            ->first();
        $dataSource = $this->dataSourceLocator->forWorkspace($workspace);

        if ($account === null || $dataSource === null || ! ($dataSource->settings['reading_verified'] ?? false)) {
            return null;
        }

        $settings = is_array($account->settings) ? $account->settings : [];
        $newDatabase = filled($odooDatabase) ? $odooDatabase : null;
        $newKey = filled($apiKey) ? $apiKey : ($account->credentials['api_key'] ?? null);

        if ($newKey === ($account->credentials['api_key'] ?? null)
            && $baseUrl === $account->base_url
            && $newDatabase === ($settings['odoo_db'] ?? null)
        ) {
            return null;
        }

        $trial = $account->replicate();
        $trial->base_url = $baseUrl;
        $trial->settings = [...$settings, 'odoo_db' => $newDatabase];
        $trial->credentials = ['api_key' => $newKey];

        return [
            'data_source' => $dataSource,
            'account' => $account,
            'check' => $this->connectionChecker->check($trial),
            'kept_previous' => true,
        ];
    }

    public function setReadingEnabled(User $user, Workspace $workspace, DataSource $dataSource, bool $enabled): DataSource
    {
        $this->access->assertCanManage($user, $workspace);

        $settings = is_array($dataSource->settings) ? $dataSource->settings : [];

        if ($enabled && ! ($settings['reading_verified'] ?? false)) {
            throw new InvalidArgumentException(__('odoo.connection.reading.requires_verified_connection'));
        }

        return DB::transaction(function () use ($dataSource, $enabled, $workspace): DataSource {
            $locked = DataSource::withoutWorkspaceScope()
                ->whereKey($dataSource->id)
                ->where('workspace_id', $workspace->id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->is_active = $enabled;
            $locked->save();

            if ($enabled) {
                $this->intakeSinceService->ensureInitialized($locked);
            }

            return $locked->fresh();
        });
    }

    /**
     * @return array{account: ConnectorAccount, check: OdooConnectionCheckResult}
     */
    public function verifyAndReplaceApiKey(
        User $user,
        Workspace $workspace,
        DataSource $dataSource,
        ConnectorAccount $account,
        string $apiKey,
    ): array {
        $this->access->assertCanManage($user, $workspace);

        if ((string) $dataSource->workspace_id !== (string) $workspace->id) {
            throw new OdooIntakeValidationException(__('odoo.errors.access_denied'));
        }

        if ((string) $account->workspace_id !== (string) $workspace->id) {
            throw new OdooIntakeValidationException(__('odoo.errors.access_denied'));
        }

        $settings = OdooSourceSettings::from($dataSource);

        if ((string) $account->id !== (string) $settings->connectorAccountId) {
            throw new OdooIntakeValidationException(__('odoo.errors.access_denied'));
        }

        if ($apiKey === '') {
            throw new InvalidArgumentException(__('odoo.connection.validation.api_key_required'));
        }

        $trial = $account->replicate();
        $trial->credentials = ['api_key' => $apiKey];
        $check = $this->connectionChecker->check($trial);

        if ($check->status !== 'ok') {
            return [
                'account' => $account->fresh(),
                'check' => $check,
            ];
        }

        $account->credentials = ['api_key' => $apiKey];
        $account->save();

        DB::transaction(function () use ($dataSource, $check): void {
            $locked = DataSource::withoutWorkspaceScope()
                ->whereKey($dataSource->id)
                ->lockForUpdate()
                ->firstOrFail();

            $sourceSettings = is_array($locked->settings) ? $locked->settings : [];
            $sourceSettings['last_connection_check_status'] = $check->status;
            $sourceSettings['last_connection_check_at'] = CarbonImmutable::now()->toIso8601String();
            $sourceSettings['reading_verified'] = true;
            $locked->settings = $sourceSettings;
            $locked->save();
        });

        $this->cursorResume->resumeAllAfterSuccessfulAuth($dataSource->fresh());

        return [
            'account' => $account->fresh(),
            'check' => $check,
        ];
    }

    public function updateKeyExpiry(User $user, Workspace $workspace, ConnectorAccount $account, string $keyExpiresAt): ConnectorAccount
    {
        $this->access->assertCanManage($user, $workspace);

        if ($keyExpiresAt === '') {
            throw new InvalidArgumentException(__('odoo.connection.validation.key_expires_required'));
        }

        $settings = is_array($account->settings) ? $account->settings : [];
        $settings['key_expires_at'] = CarbonImmutable::parse($keyExpiresAt)->startOfDay()->toDateString();
        $account->settings = $settings;
        $account->save();

        return $account->fresh();
    }

    private function resolveAccount(Workspace $workspace, ConnectorDefinition $definition, ?string $existingAccountId): ConnectorAccount
    {
        if ($existingAccountId !== null && $existingAccountId !== '') {
            $account = ConnectorAccount::withoutWorkspaceScope()
                ->whereKey($existingAccountId)
                ->where('workspace_id', $workspace->id)
                ->firstOrFail();

            if ($account->connector_definition_id !== $definition->id) {
                throw new InvalidArgumentException('Invalid connector account.');
            }

            return $account;
        }

        return new ConnectorAccount([
            'workspace_id' => $workspace->id,
            'connector_definition_id' => $definition->id,
        ]);
    }
}
