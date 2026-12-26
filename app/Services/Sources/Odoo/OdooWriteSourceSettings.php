<?php

namespace App\Services\Sources\Odoo;

use App\Models\ConnectorAccount;
use App\Models\DataSource;
use InvalidArgumentException;

final readonly class OdooWriteSourceSettings
{
    public function __construct(
        public ?string $writeConnectorAccountId,
        public bool $writingVerified,
        public bool $writeEnabled,
        public OdooWriteScope $writeScope,
        public ?string $odooDatabase,
        /** Approved names of products taken from the queue go back by themselves, also outside the list of the write scope. */
        public bool $returnsNames = false,
        /** @var list<int>|null a trial: only these cards of Odoo; null: every new product */
        public ?array $returnNamesOnly = null,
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
            returnsNames: (bool) ($settings['return_names'] ?? false),
            returnNamesOnly: is_array($settings['return_names_only'] ?? null) ? array_values(array_map(intval(...), $settings['return_names_only'])) : null,
        );
    }

    public function returnsNameOf(int $odooId): bool
    {
        return $this->returnsNames && ($this->returnNamesOnly === null || in_array($odooId, $this->returnNamesOnly, true));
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
