<?php

namespace App\Services\Sources\Odoo;

use App\Models\ConnectorAccount;
use App\Models\DataSource;
use InvalidArgumentException;

final readonly class OdooSourceSettings
{
    /**
     * @param  array<string, string>  $fieldMap
     * @param  list<string>  $hashExclude
     */
    public function __construct(
        public string $connectorAccountId,
        public array $fieldMap,
        public array $hashExclude,
        public int $pageSize,
        public int $readIntervalMinutes,
        public int $overlapSeconds,
        public int $missingThreshold,
        public int $maxPagesPerRun,
        public string|bool|null $intakeSince,
        public int $reconcileShrinkGuardPercent,
        public ?string $odooDatabase,
        public ?string $odooVersion,
        public ?string $keyExpiresAt,
        /** @var list<int>|null */
        public ?array $companyIds,
        public OdooReadScope $readScope,
    ) {}

    public static function from(DataSource $dataSource, ?ConnectorAccount $account = null): self
    {
        $settings = is_array($dataSource->settings) ? $dataSource->settings : [];

        $connectorAccountId = $settings['connector_account_id'] ?? null;
        if (! is_string($connectorAccountId) || $connectorAccountId === '') {
            throw new InvalidArgumentException('Odoo data source requires connector_account_id.');
        }

        $fieldMap = $settings['field_map'] ?? [];
        if (! is_array($fieldMap)) {
            $fieldMap = [];
        }

        $normalizedMap = [];
        foreach ($fieldMap as $canonical => $odooField) {
            if (is_string($canonical) && is_string($odooField)) {
                $normalizedMap[$canonical] = $odooField;
            }
        }

        (new OdooFieldAllowlist)->assertFieldMapValid($normalizedMap);

        $readScope = OdooReadScope::fromDataSourceSettings($settings, $normalizedMap);

        $hashExclude = $settings['hash_exclude'] ?? [
            'seo_name_uk',
            'seo_name_ru',
            'seo_name_en',
            'seo_name_de',
            'list_price',
        ];

        if (! is_array($hashExclude)) {
            $hashExclude = ['list_price'];
        }

        $hashExclude = array_values(array_unique([
            ...array_filter($hashExclude, is_string(...)),
            'list_price',
        ]));

        $pageSize = self::boundedInt($settings['page_size'] ?? 200, 200, 1, 1000);
        $readIntervalMinutes = self::boundedInt($settings['read_interval_minutes'] ?? 15, 15, 1, 1440);
        $overlapSeconds = self::boundedInt($settings['overlap_seconds'] ?? 3600, 3600, 0, 86400);
        $missingThreshold = self::boundedInt($settings['missing_threshold'] ?? 3, 3, 1, 100);
        $maxPagesPerRun = self::boundedInt($settings['max_pages_per_run'] ?? 25, 25, 1, 500);
        $reconcileShrinkGuard = self::boundedInt($settings['reconcile_shrink_guard'] ?? 30, 30, 1, 100);

        $intakeSince = $settings['intake_since'] ?? null;
        if ($intakeSince !== null && $intakeSince !== 'all' && ! is_string($intakeSince)) {
            $intakeSince = null;
        }

        $accountSettings = is_array($account?->settings) ? $account->settings : [];

        $odooDb = isset($accountSettings['odoo_db']) && is_string($accountSettings['odoo_db'])
            ? $accountSettings['odoo_db']
            : null;

        $odooVersion = isset($accountSettings['odoo_version']) && is_string($accountSettings['odoo_version'])
            ? $accountSettings['odoo_version']
            : null;

        $keyExpiresAt = isset($accountSettings['key_expires_at']) && is_string($accountSettings['key_expires_at'])
            ? $accountSettings['key_expires_at']
            : null;

        $companyIds = $accountSettings['company_ids'] ?? null;
        if (is_array($companyIds)) {
            $companyIds = array_values(array_filter($companyIds, is_int(...)));
        } else {
            $companyIds = null;
        }

        return new self(
            connectorAccountId: $connectorAccountId,
            fieldMap: $normalizedMap,
            hashExclude: $hashExclude,
            pageSize: $pageSize,
            readIntervalMinutes: $readIntervalMinutes,
            overlapSeconds: $overlapSeconds,
            missingThreshold: $missingThreshold,
            maxPagesPerRun: $maxPagesPerRun,
            intakeSince: $intakeSince,
            reconcileShrinkGuardPercent: $reconcileShrinkGuard,
            odooDatabase: $odooDb,
            odooVersion: $odooVersion,
            keyExpiresAt: $keyExpiresAt,
            companyIds: $companyIds,
            readScope: $readScope,
        );
    }

    public function assertAccountInSameWorkspace(DataSource $dataSource, ConnectorAccount $account): void
    {
        if ((string) $account->workspace_id !== (string) $dataSource->workspace_id) {
            throw new InvalidArgumentException('connector_account_id must belong to the same workspace as the data source.');
        }

        if ((string) $account->id !== $this->connectorAccountId) {
            throw new InvalidArgumentException('connector_account_id does not match resolved account.');
        }

        $definitionCode = $account->connectorDefinition?->code;

        if ($definitionCode !== 'odoo') {
            throw new InvalidArgumentException('connector_account must be an Odoo connector account.');
        }
    }

    private static function boundedInt(mixed $value, int $default, int $min, int $max): int
    {
        if (! is_int($value)) {
            return $default;
        }

        return max($min, min($max, $value));
    }
}
