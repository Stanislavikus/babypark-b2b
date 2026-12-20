<?php

namespace App\Services\Sources\Odoo;

use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sources\Odoo\Exceptions\OdooAccessDeniedException;
use App\Support\Connectors\ConnectorAuthorization;

final class OdooConnectorAccess
{
    public function __construct(
        private readonly ConnectorAuthorization $connectorAuthorization,
    ) {}

    public function assertCanManage(User $user, Workspace $workspace): void
    {
        if (! $this->connectorAuthorization->canManage($user, $workspace)) {
            throw new OdooAccessDeniedException;
        }
    }

    public function assertRecordInScope(Workspace $workspace, DataSource $dataSource, SourceRecord $record): void
    {
        if ((string) $record->workspace_id !== (string) $workspace->id
            || (string) $record->data_source_id !== (string) $dataSource->id) {
            throw new OdooAccessDeniedException;
        }
    }

    public function assertProductInWorkspace(Workspace $workspace, Product $product): void
    {
        if ((string) $product->workspace_id !== (string) $workspace->id) {
            throw new OdooAccessDeniedException;
        }
    }

    public function assertVariantInWorkspace(Workspace $workspace, ProductVariant $variant): void
    {
        if ((string) $variant->workspace_id !== (string) $workspace->id) {
            throw new OdooAccessDeniedException;
        }
    }
}
