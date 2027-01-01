<?php

namespace App\Services\Sources\Odoo;

use App\Models\DataSource;
use App\Services\Sources\Records\SourceCursorStore;

final class OdooSourceCursorResumeService
{
    public function __construct(
        private readonly SourceCursorStore $cursorStore,
    ) {}

    public function resumeAllAfterSuccessfulAuth(DataSource $dataSource): void
    {
        foreach (
            [
                OdooProductReader::SCOPE_TEMPLATE,
                OdooProductReader::SCOPE_VARIANT,
                'product.template:reconcile',
                'product.product:reconcile',
            ] as $scope
        ) {
            $this->cursorStore->resume($dataSource, $scope);
        }
    }
}
