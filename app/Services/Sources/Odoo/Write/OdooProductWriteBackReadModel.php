<?php

namespace App\Services\Sources\Odoo\Write;

use App\Models\Product;
use App\Models\SourceWriteOperation;
use App\Models\Workspace;
use App\Services\Sources\Odoo\OdooDataSourceLocator;
use Illuminate\Support\Collection;

final class OdooProductWriteBackReadModel
{
    public function __construct(
        private readonly OdooDataSourceLocator $dataSourceLocator,
        private readonly OdooWriteBackContextResolver $contextResolver,
        private readonly OdooWriteOperationPresenter $presenter,
    ) {}

    public function isVisible(Product $product): bool
    {
        $workspace = Workspace::query()->find($product->workspace_id);
        if ($workspace === null) {
            return false;
        }

        $source = $this->dataSourceLocator->forWorkspace($workspace);
        if ($source === null) {
            return false;
        }

        return $this->contextResolver->templateRecord($source, $product) !== null;
    }

    /**
     * @return array{
     *   odoo_name: ?string,
     *   last_categories_text: ?string,
     *   operations: list<array<string, mixed>>,
     *   can_retry_name: bool,
     *   can_retry_status: bool
     * }
     */
    public function forProduct(Product $product): array
    {
        $workspace = Workspace::query()->find($product->workspace_id);
        $source = $workspace !== null ? $this->dataSourceLocator->forWorkspace($workspace) : null;
        $record = $source !== null ? $this->contextResolver->templateRecord($source, $product) : null;

        if ($record === null) {
            return [
                'odoo_name' => null,
                'last_categories_text' => null,
                'operations' => [],
                'can_retry_name' => false,
                'can_retry_status' => false,
            ];
        }

        $snapshot = is_array($record->source_snapshot) ? $record->source_snapshot : [];
        $odooName = isset($snapshot['name']) && is_string($snapshot['name']) ? $snapshot['name'] : null;

        /** @var Collection<int, SourceWriteOperation> $operations */
        $operations = SourceWriteOperation::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('product_id', $product->id)
            ->orderByDesc('requested_at')
            ->limit(10)
            ->get();

        $lastStatusApplied = SourceWriteOperation::withoutWorkspaceScope()
            ->where('workspace_id', $product->workspace_id)
            ->where('product_id', $product->id)
            ->where('operation', 'set_status')
            ->whereIn('status', ['applied', 'unchanged'])
            ->orderByDesc('completed_at')
            ->first();

        $rows = $operations->map(function (SourceWriteOperation $operation): array {
            $reason = $operation->status->value === 'proposed'
                ? $this->presenter->proposedReasonLabel($operation->reason)
                : $this->presenter->reasonLabel($operation->reason);

            return [
                'id' => (string) $operation->id,
                'requested_at' => $operation->requested_at?->timezone(config('app.timezone'))->format('d.m.Y H:i'),
                'operation' => $this->presenter->operationLabel($operation),
                'status' => $this->presenter->statusLabel($operation),
                'reason' => $reason,
                'applied_value' => $operation->applied_value,
                'operation_type' => $operation->operation->value,
                'status_raw' => $operation->status->value,
            ];
        })->values()->all();

        // Retry is offered by the NEWEST operation of each type only: an old failure that was
        // later followed by a success must not keep a "retry" button on the card.
        $canRetry = static function (string $type) use ($operations): bool {
            /** @var SourceWriteOperation|null $latest */
            $latest = $operations->first(fn (SourceWriteOperation $op): bool => $op->operation->value === $type);

            return $latest !== null && in_array($latest->status->value, ['failed', 'rejected_stale'], true);
        };

        return [
            'odoo_name' => $odooName,
            'last_categories_text' => $lastStatusApplied?->intended_value ?: $lastStatusApplied?->applied_value,
            'operations' => $rows,
            'can_retry_name' => $canRetry('set_name'),
            'can_retry_status' => $canRetry('set_status'),
        ];
    }
}
