<?php

namespace App\Services\Sources\Odoo;

use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Services\Sources\Odoo\Exceptions\OdooClientException;

final class OdooCategoryReader
{
    private const string MODEL = 'product.category';

    public function __construct(
        private readonly OdooJson2Client $client,
        private readonly OdooFieldAllowlist $fieldAllowlist,
        private readonly StoredSourceCategoryUpserter $categoryUpserter,
        private readonly OdooValueNormalizer $normalizer,
    ) {}

    public function run(DataSource $dataSource, bool $dryRun = false): OdooRunCounters
    {
        $account = $this->resolveAccount($dataSource);
        $settings = OdooSourceSettings::from($dataSource, $account);

        $fields = $this->fieldAllowlist->allowedFieldsFor(self::MODEL, $settings->fieldMap);
        $seen = [];
        $lastId = 0;
        $listingComplete = true;
        $counters = new OdooRunCounters;

        while (true) {
            try {
                $response = $this->client->call(
                    $account,
                    self::MODEL,
                    'search_read',
                    [
                        'domain' => [['id', '>', $lastId]],
                        'fields' => $fields,
                        'limit' => $settings->pageSize,
                        'order' => 'id asc',
                        'context' => ['active_test' => false],
                    ],
                    $settings->odooDatabase,
                    $settings->fieldMap,
                );
            } catch (OdooClientException) {
                $listingComplete = false;
                break;
            }

            $rows = $this->extractRecords($response);

            if ($rows === null) {
                $listingComplete = false;
                break;
            }

            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                if (! is_array($row) || ! isset($row['id']) || ! is_int($row['id'])) {
                    $listingComplete = false;
                    break 2;
                }

                $externalId = (string) $row['id'];
                $seen[] = $externalId;
                $lastId = (int) $row['id'];
                $counters->read++;

                if ($dryRun) {
                    continue;
                }

                $localized = [];
                foreach (['name_en', 'name_de'] as $canonical) {
                    if (isset($settings->fieldMap[$canonical])) {
                        $localized[$canonical] = $this->normalizer->odooString($row[$settings->fieldMap[$canonical]] ?? null);
                    }
                }

                $parent = $row['parent_id'] ?? null;
                $parentId = null;
                if (is_array($parent) && isset($parent[0])) {
                    $parentId = (string) $parent[0];
                }

                $this->categoryUpserter->upsert($dataSource, [
                    'external_id' => $externalId,
                    'parent_external_id' => $parentId,
                    'name' => (string) ($this->normalizer->odooString($row['name'] ?? null) ?? ''),
                    'localized_names' => array_filter($localized, fn ($value) => $value !== null),
                ]);
            }

            if (count($rows) < $settings->pageSize) {
                break;
            }
        }

        if (! $dryRun) {
            $this->categoryUpserter->markAbsentAsMissing($dataSource, $seen, $listingComplete);
        }

        return $counters;
    }

    private function resolveAccount(DataSource $dataSource): ConnectorAccount
    {
        $settings = OdooSourceSettings::from($dataSource);

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->whereKey($settings->connectorAccountId)
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('is_enabled', true)
            ->firstOrFail();

        $settings->assertAccountInSameWorkspace($dataSource, $account);

        return $account;
    }

    /**
     * @param  array<int|string, mixed>  $response
     * @return list<array<string, mixed>>|null
     */
    private function extractRecords(array $response): ?array
    {
        if (array_is_list($response)) {
            return $response;
        }

        if (isset($response['records']) && is_array($response['records'])) {
            return array_values(array_filter($response['records'], is_array(...)));
        }

        return null;
    }
}
