<?php

namespace App\Services\Sources\Odoo\Write;

use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooDataSourceLocator;
use App\Services\Sources\Odoo\OdooSourceSettings;
use App\Services\Sources\Odoo\OdooWriteSourceSettings;

final readonly class OdooWriteBackContextResolver
{
    public function __construct(
        private OdooDataSourceLocator $dataSourceLocator,
    ) {}

    public function odooSource(Workspace $workspace): ?DataSource
    {
        return $this->dataSourceLocator->forWorkspace($workspace);
    }

    public function templateRecord(DataSource $dataSource, Product $product): ?SourceRecord
    {
        return SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('external_model', 'product.template')
            ->where('product_id', $product->id)
            ->first();
    }

    public function readerAccount(DataSource $dataSource): ConnectorAccount
    {
        $settings = OdooSourceSettings::from($dataSource);

        return ConnectorAccount::withoutWorkspaceScope()->findOrFail($settings->connectorAccountId);
    }

    public function writerAccount(DataSource $dataSource): ?ConnectorAccount
    {
        $writeSettings = OdooWriteSourceSettings::from($dataSource);
        if ($writeSettings->writeConnectorAccountId === null) {
            return null;
        }

        return ConnectorAccount::withoutWorkspaceScope()->find($writeSettings->writeConnectorAccountId);
    }
}
