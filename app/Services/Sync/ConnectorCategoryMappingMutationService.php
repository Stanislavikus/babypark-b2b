<?php

namespace App\Services\Sync;

use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductCategory;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ConnectorCategoryMappingMutationService
{
    public function __construct(
        private readonly WorkspaceAuthorization $workspaceAuthorization,
    ) {}

    public function save(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        int $masterCategoryId,
        string $externalCategoryId,
        ?string $adobeProductAttributeSetId = null,
    ): ConnectorCategoryMapping {
        $this->assertCanManage($actor, $workspace);
        $this->assertAccount($workspace, $account);
        $externalCategoryId = trim($externalCategoryId);

        if ($externalCategoryId === '') {
            throw ValidationException::withMessages([
                'external_category_id' => __('magento_structure.validation.external_category_required'),
            ]);
        }

        return DB::transaction(function () use ($workspace, $account, $masterCategoryId, $externalCategoryId, $adobeProductAttributeSetId): ConnectorCategoryMapping {
            $this->assertMasterCategory($workspace->id, $masterCategoryId);
            $this->assertMagentoCategory($workspace->id, (string) $account->id, $externalCategoryId);

            if ($adobeProductAttributeSetId !== null && $adobeProductAttributeSetId !== '') {
                $this->assertAttributeSet($workspace->id, (string) $account->id, $adobeProductAttributeSetId);
            } else {
                $adobeProductAttributeSetId = null;
            }

            $existing = ConnectorCategoryMapping::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('connector_account_id', $account->id)
                ->where('category_id', $masterCategoryId)
                ->first();

            if ($existing instanceof ConnectorCategoryMapping) {
                $existing->fill([
                    'external_category_id' => $externalCategoryId,
                    'adobe_product_attribute_set_id' => $adobeProductAttributeSetId,
                ]);
                $existing->save();

                return $existing;
            }

            return ConnectorCategoryMapping::withoutWorkspaceScope()->create([
                'id' => (string) Str::uuid(),
                'workspace_id' => $workspace->id,
                'connector_account_id' => $account->id,
                'category_id' => $masterCategoryId,
                'external_category_id' => $externalCategoryId,
                'adobe_product_attribute_set_id' => $adobeProductAttributeSetId,
            ]);
        });
    }

    public function clear(User $actor, Workspace $workspace, ConnectorAccount $account, int $masterCategoryId): void
    {
        $this->assertCanManage($actor, $workspace);
        $this->assertAccount($workspace, $account);

        ConnectorCategoryMapping::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $account->id)
            ->where('category_id', $masterCategoryId)
            ->first()
            ?->delete();
    }

    /**
     * @param  list<array{category_id: int, external_category_id: string, adobe_product_attribute_set_id: ?string}>  $rows
     */
    public function saveMany(User $actor, Workspace $workspace, ConnectorAccount $account, array $rows): void
    {
        DB::transaction(function () use ($actor, $workspace, $account, $rows): void {
            foreach ($rows as $row) {
                $this->save(
                    $actor,
                    $workspace,
                    $account,
                    (int) $row['category_id'],
                    (string) $row['external_category_id'],
                    isset($row['adobe_product_attribute_set_id']) ? (string) $row['adobe_product_attribute_set_id'] : null,
                );
            }
        });
    }

    private function assertCanManage(User $actor, Workspace $workspace): void
    {
        if (! $this->workspaceAuthorization->allows($actor, $workspace, WorkspacePermissions::MANAGE_SYNC_CONFIGURATIONS)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    private function assertAccount(Workspace $workspace, ConnectorAccount $account): void
    {
        if ((string) $account->workspace_id !== (string) $workspace->id) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    private function assertMasterCategory(string $workspaceId, int $categoryId): void
    {
        $exists = Category::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereKey($categoryId)
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'category_id' => __('magento_structure.validation.master_category_invalid'),
            ]);
        }
    }

    private function assertMagentoCategory(string $workspaceId, string $accountId, string $externalCategoryId): void
    {
        $category = AdobeProductCategory::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('connector_account_id', $accountId)
            ->where('external_category_id', $externalCategoryId)
            ->first();

        if (! $category instanceof AdobeProductCategory) {
            throw ValidationException::withMessages([
                'external_category_id' => __('magento_structure.validation.magento_category_missing'),
            ]);
        }
    }

    private function assertAttributeSet(string $workspaceId, string $accountId, string $setId): void
    {
        $set = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('connector_account_id', $accountId)
            ->whereKey($setId)
            ->first();

        if (! $set instanceof AdobeProductAttributeSet || $set->missing_since !== null) {
            throw ValidationException::withMessages([
                'adobe_product_attribute_set_id' => __('magento_structure.validation.attribute_set_unavailable'),
            ]);
        }
    }
}
