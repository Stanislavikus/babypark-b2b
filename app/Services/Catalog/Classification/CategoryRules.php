<?php

namespace App\Services\Catalog\Classification;

use App\Models\CategoryRuleVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A rule keeps its id for ever and gets a new version when its ground changes, so a decision can be traced to what was true then. */
final class CategoryRules
{
    /** @param array<string, mixed> $basis everything the answer of the rule depends on */
    public function current(string $workspaceId, string $key, array $basis): CategoryRule
    {
        $fingerprint = hash('sha256', json_encode($basis, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return DB::transaction(function () use ($workspaceId, $key, $basis, $fingerprint): CategoryRule {
            $last = CategoryRuleVersion::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('rule_key', $key)->latest('version')->lockForUpdate()->first();
            if ($last === null || $last->fingerprint !== $fingerprint) {
                $last = CategoryRuleVersion::withoutWorkspaceScope()->create(['workspace_id' => $workspaceId, 'rule_key' => $key, 'rule_id' => $last->rule_id ?? (string) Str::uuid(),
                    'version' => ($last->version ?? 0) + 1, 'basis' => $basis, 'fingerprint' => $fingerprint]);
            }

            return new CategoryRule((string) $last->rule_id, (int) $last->version);
        });
    }
}
