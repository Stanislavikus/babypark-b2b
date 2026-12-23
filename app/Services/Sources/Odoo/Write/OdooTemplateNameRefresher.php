<?php

namespace App\Services\Sources\Odoo\Write;

use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Services\Sources\Odoo\OdooFieldAllowlist;
use App\Services\Sources\Odoo\OdooJson2Client;
use App\Services\Sources\Odoo\OdooProductRecordMapper;
use App\Services\Sources\Odoo\OdooSourceSettings;
use App\Services\Sources\Records\SourceRecordUpserter;

final class OdooTemplateNameRefresher
{
    public function __construct(
        private readonly OdooJson2Client $reader,
        private readonly OdooProductRecordMapper $mapper,
        private readonly OdooFieldAllowlist $allowlist,
        private readonly SourceRecordUpserter $upserter,
        private readonly OdooWriteBackEchoSuppressor $echoSuppressor,
    ) {}

    public function refresh(DataSource $dataSource, ConnectorAccount $readerAccount, SourceRecord $sourceRecord): void
    {
        $settings = OdooSourceSettings::from($dataSource, $readerAccount);
        $odooId = (int) $sourceRecord->external_id;
        $fields = $this->allowlist->allowedFieldsFor('product.template', $settings->fieldMap);

        $response = $this->reader->call(
            $readerAccount,
            'product.template',
            'read',
            [
                'ids' => [$odooId],
                'fields' => $fields,
            ],
            $settings->odooDatabase,
            $settings->fieldMap,
        );

        $rows = $response['result'] ?? $response;

        if (! is_array($rows) || ! isset($rows[0]) || ! is_array($rows[0])) {
            return;
        }

        $input = $this->mapper->mapTemplate(
            $rows[0],
            $settings->fieldMap,
            $settings->hashExclude,
            null,
        );

        $input = $this->echoSuppressor->apply($sourceRecord, $input);
        $this->upserter->upsert($dataSource, $input);
    }
}
