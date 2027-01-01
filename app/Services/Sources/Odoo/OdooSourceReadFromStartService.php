<?php

namespace App\Services\Sources\Odoo;

use App\Models\DataSource;
use App\Services\Sources\Records\SourceCursorStore;

final class OdooSourceReadFromStartService
{
    public function __construct(
        private readonly SourceCursorStore $cursorStore,
    ) {}

    public function resetTemplateReadCursors(DataSource $dataSource): void
    {
        foreach ([OdooProductReader::SCOPE_TEMPLATE, OdooProductReader::SCOPE_VARIANT] as $scope) {
            $this->cursorStore->resetReadPagination($dataSource, $scope);
        }
    }
}
