<?php

namespace App\Services\Sources\Odoo;

use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\SourceRecord;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class OdooWriteSourceSettings
{
    public function __construct(
        public ?string $writeConnectorAccountId,
        public bool $writingVerified,
        public bool $writeEnabled,
        public OdooWriteScope $writeScope,
        public ?string $odooDatabase,
        /** Approved names of products created in Odoo since this moment go back by themselves, also outside the list of the write scope. */
        public ?CarbonImmutable $returnsNamesSince = null,
    ) {}

    public static function from(DataSource $dataSource, ?ConnectorAccount $writerAccount = null): self
    {
        $settings = is_array($dataSource->settings) ? $dataSource->settings : [];

        $writeConnectorAccountId = $settings['write_connector_account_id'] ?? null;
        $writeConnectorAccountId = is_string($writeConnectorAccountId) && $writeConnectorAccountId !== ''
            ? $writeConnectorAccountId
            : null;

        $writingVerified = (bool) ($settings['writing_verified'] ?? false);
        $writeEnabled = (bool) ($settings['write_enabled'] ?? false);

        $accountSettings = is_array($writerAccount?->settings) ? $writerAccount->settings : [];
        $odooDb = isset($accountSettings['odoo_db']) && is_string($accountSettings['odoo_db'])
            ? $accountSettings['odoo_db']
            : null;

        return new self(
            writeConnectorAccountId: $writeConnectorAccountId,
            writingVerified: $writingVerified,
            writeEnabled: $writeEnabled,
            writeScope: OdooWriteScope::fromDataSourceSettings($settings),
            odooDatabase: $odooDb,
            returnsNamesSince: filled($settings['return_names_since'] ?? null) ? CarbonImmutable::parse($settings['return_names_since'])->utc() : null,
        );
    }

    public function returnsNames(): bool
    {
        return $this->returnsNamesSince !== null;
    }

    /** Older cards stay as they are, also when the platform reads them for the first time only now. */
    public function returnsNameOf(SourceRecord $record): bool
    {
        $created = $record->source_snapshot['create_date'] ?? null;

        return $this->returnsNamesSince !== null
            && is_string($created) && $created !== ''
            && CarbonImmutable::parse($created, 'UTC')->gte($this->returnsNamesSince)
            && $record->first_seen_at?->gte($this->returnsNamesSince) === true;
    }

    public function isOperational(): bool
    {
        return $this->writeEnabled
            && $this->writingVerified
            && $this->writeConnectorAccountId !== null;
    }

    public function assertWriterAccount(DataSource $dataSource, ConnectorAccount $account): void
    {
        if ((string) $account->workspace_id !== (string) $dataSource->workspace_id) {
            throw new InvalidArgumentException('write_connector_account must belong to the same workspace.');
        }

        if ($this->writeConnectorAccountId === null || (string) $account->id !== $this->writeConnectorAccountId) {
            throw new InvalidArgumentException('Invalid write connector account.');
        }

        $accountSettings = is_array($account->settings) ? $account->settings : [];
        if (($accountSettings['role'] ?? null) !== 'writer') {
            throw new InvalidArgumentException('Connector account is not an Odoo writer.');
        }

        if ($account->connectorDefinition?->code !== 'odoo') {
            throw new InvalidArgumentException('Writer must be an Odoo connector account.');
        }
    }
}
