<?php

namespace App\Services\Sources\Odoo;

use App\Enums\ConnectorDefinitionStatus;
use App\Enums\ConnectorDirection;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDefinition;
use App\Models\DataSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Exceptions\OdooIntakeValidationException;
use App\Services\Sources\Odoo\Write\OdooWriteClient;
use App\Services\Sources\Odoo\Write\OdooWriteNormalizedOutcome;
use App\Services\Sources\Odoo\Write\OdooWriteResponseNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class OdooWriterConnectionSetupService
{
    private const string PROBE_CONFIRMED_REASON = 'one_id_per_call';

    public function __construct(
        private readonly OdooConnectorAccess $access,
        private readonly OdooWriteClient $writeClient,
        private readonly OdooWriteResponseNormalizer $normalizer,
    ) {}

    public function setWriteEnabled(User $user, Workspace $workspace, DataSource $dataSource, bool $enabled): DataSource
    {
        $this->access->assertCanManage($user, $workspace);

        return DB::transaction(function () use ($dataSource, $enabled, $workspace): DataSource {
            $locked = DataSource::withoutWorkspaceScope()
                ->whereKey($dataSource->id)
                ->where('workspace_id', $workspace->id)
                ->lockForUpdate()
                ->firstOrFail();

            $settings = is_array($locked->settings) ? $locked->settings : [];

            if ($enabled && ! ($settings['writing_verified'] ?? false)) {
                throw new InvalidArgumentException(__('odoo.write.errors.requires_verified_writer'));
            }

            $settings['write_enabled'] = $enabled;
            $locked->settings = $settings;
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * @return array{data_source: DataSource, account: ConnectorAccount, ok: bool, kept_previous: bool}
     */
    public function saveAndVerifyWriteKey(
        User $user,
        Workspace $workspace,
        DataSource $dataSource,
        ConnectorAccount $readerAccount,
        ?string $apiKey,
        string $keyExpiresAt,
    ): array {
        $this->access->assertCanManage($user, $workspace);

        if ($keyExpiresAt === '') {
            throw new InvalidArgumentException(__('odoo.connection.validation.key_expires_required'));
        }

        $expires = CarbonImmutable::parse($keyExpiresAt)->startOfDay();

        $probed = null;
        $workingWriter = $this->workingWriter($workspace, $dataSource);
        if ($workingWriter !== null && filled($apiKey) && $apiKey !== ($workingWriter->credentials['api_key'] ?? null)) {
            $trial = $workingWriter->replicate();
            $trial->base_url = $readerAccount->base_url;
            $trial->settings = [
                ...(is_array($workingWriter->settings) ? $workingWriter->settings : []),
                'odoo_db' => is_array($readerAccount->settings) ? ($readerAccount->settings['odoo_db'] ?? null) : null,
            ];
            $trial->credentials = ['api_key' => $apiKey];

            $probed = $this->probeWriter($trial);

            if (! $probed) {
                return [
                    'data_source' => $dataSource,
                    'account' => $workingWriter,
                    'ok' => false,
                    'kept_previous' => true,
                ];
            }
        }

        $definition = ConnectorDefinition::query()->firstOrCreate(
            ['code' => 'odoo'],
            [
                'name' => 'Odoo',
                'direction' => ConnectorDirection::Both,
                'status' => ConnectorDefinitionStatus::Draft,
            ],
        );

        $saved = DB::transaction(function () use (
            $workspace,
            $dataSource,
            $readerAccount,
            $apiKey,
            $expires,
            $definition,
        ): array {
            if ((string) $dataSource->workspace_id !== (string) $workspace->id) {
                throw new OdooIntakeValidationException(__('odoo.errors.access_denied'));
            }

            $sourceSettings = is_array($dataSource->settings) ? $dataSource->settings : [];
            $existingWriterId = $sourceSettings['write_connector_account_id'] ?? null;

            $writer = null;
            if (is_string($existingWriterId) && $existingWriterId !== '') {
                $writer = ConnectorAccount::withoutWorkspaceScope()
                    ->whereKey($existingWriterId)
                    ->where('workspace_id', $workspace->id)
                    ->first();
            }

            if ($writer === null) {
                $readerSettings = is_array($readerAccount->settings) ? $readerAccount->settings : [];
                $writer = new ConnectorAccount([
                    'workspace_id' => $workspace->id,
                    'connector_definition_id' => $definition->id,
                    'name' => $readerAccount->name.' · write',
                    'base_url' => $readerAccount->base_url,
                    'auth_profile' => 'api_key',
                    'is_enabled' => true,
                    'settings' => [
                        'role' => 'writer',
                        'odoo_db' => $readerSettings['odoo_db'] ?? null,
                        'key_expires_at' => $expires->toDateString(),
                    ],
                ]);
            }

            $writerSettings = is_array($writer->settings) ? $writer->settings : [];
            $writerSettings['role'] = 'writer';
            $writerSettings['odoo_db'] = is_array($readerAccount->settings) ? ($readerAccount->settings['odoo_db'] ?? null) : null;
            $writerSettings['key_expires_at'] = $expires->toDateString();
            $writer->settings = $writerSettings;
            $writer->base_url = $readerAccount->base_url;

            if ($apiKey !== null && $apiKey !== '') {
                $writer->credentials = ['api_key' => $apiKey];
            } elseif (! is_array($writer->credentials) || ($writer->credentials['api_key'] ?? '') === '') {
                throw new InvalidArgumentException(__('odoo.connection.validation.api_key_required'));
            }

            $writer->save();

            $sourceSettings['write_connector_account_id'] = (string) $writer->id;
            $dataSource->settings = $sourceSettings;
            $dataSource->save();

            return [
                'data_source' => $dataSource->fresh(),
                'account' => $writer->fresh(),
            ];
        });

        $ok = $probed ?? $this->probeWriter($saved['account']);

        $dataSource = DB::transaction(function () use ($saved, $ok): DataSource {
            $locked = DataSource::withoutWorkspaceScope()
                ->whereKey($saved['data_source']->id)
                ->lockForUpdate()
                ->firstOrFail();

            $settings = is_array($locked->settings) ? $locked->settings : [];
            $settings['writing_verified'] = $ok;
            if (! $ok) {
                $settings['write_enabled'] = false;
            }
            $locked->settings = $settings;
            $locked->save();

            return $locked->fresh();
        });

        return [
            'data_source' => $dataSource,
            'account' => $saved['account'],
            'ok' => $ok,
            'kept_previous' => false,
        ];
    }

    private function workingWriter(Workspace $workspace, DataSource $dataSource): ?ConnectorAccount
    {
        $settings = is_array($dataSource->settings) ? $dataSource->settings : [];
        $writerId = $settings['write_connector_account_id'] ?? null;

        if (! ($settings['writing_verified'] ?? false) || ! is_string($writerId) || $writerId === '') {
            return null;
        }

        return ConnectorAccount::withoutWorkspaceScope()
            ->whereKey($writerId)
            ->where('workspace_id', $workspace->id)
            ->first();
    }

    /**
     * Calls the write method without any card id. Odoo authorises the key first and only then
     * answers "one id per call", so a valid key is confirmed without touching a product.
     */
    public function probeWriter(ConnectorAccount $writer): bool
    {
        $requestId = (string) Str::uuid();
        $settings = is_array($writer->settings) ? $writer->settings : [];
        $odooDb = isset($settings['odoo_db']) && is_string($settings['odoo_db']) ? $settings['odoo_db'] : null;

        try {
            $call = $this->writeClient->call($writer, OdooWriteClient::METHOD_SET_NAME, [
                'ids' => [],
                'request_id' => $requestId,
                'name' => '',
                'lang' => (string) config('odoo.write.lang'),
                'expected_name' => '',
            ], $odooDb);
        } catch (\Throwable) {
            return false;
        }

        $normalized = $this->normalizer->normalize(OdooWriteClient::METHOD_SET_NAME, $call->decoded);

        return $normalized->outcome === OdooWriteNormalizedOutcome::RejectedInvalid
            && $normalized->reason === self::PROBE_CONFIRMED_REASON;
    }
}
