<?php

namespace App\Services\Connectors;

use App\Enums\ConnectorDiscoveryRunStatus;
use App\Enums\SyncDataDomain;
use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductAttributeSetMembership;
use App\Models\ConnectorAccount;
use App\Models\ConnectorDiscoveryRun;
use App\Models\SyncConfiguration;
use App\Services\ProductStructure\ProductTypeByCategory;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Keeps the fields of sets a person has already turned into a type: a new attribute or value of the store appears by itself,
 * without the button. What exists already, and a person may have corrected, stays as it is. A set nobody has connected is left
 * alone.
 */
final class ConnectedAttributeSetsRefresher
{
    public function __construct(
        private readonly AdobeProductAttributeSetFieldMaterializer $materializer,
        private readonly ConnectorDiscoveryRunDispatchService $discovery,
        private readonly ProductTypeByCategory $types,
    ) {}

    public function refresh(ConnectorAccount $account): void
    {
        $sets = $this->connected($account)->pluck('id');
        $configurations = SyncConfiguration::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)->where('data_domain', SyncDataDomain::Products)->get();

        // Taken before the first set is worked on: sets and configurations share fields.
        $known = [];
        foreach ($sets as $set) {
            $known[(string) $set] = $this->materializer->known((string) $set);
        }

        foreach ($configurations as $configuration) {
            foreach ($sets as $set) {
                try {
                    $this->materializer->materialize($account, $configuration, (string) $set, known: $known[(string) $set]);
                } catch (Throwable $exception) {
                    // One set must not stop the others.
                    report($exception);
                }
            }
        }

        // A set that left the store or a type that was switched off decides nothing any more.
        $this->types->assign((string) $account->workspace_id);
    }

    /**
     * What an attribute is (a list, a number) is read apart from the structure. It is asked for once when a connected set has got
     * an attribute since the last reading. The first reading of a connection stays with a person.
     */
    public function readNewAttributes(ConnectorAccount $account): void
    {
        $last = ConnectorDiscoveryRun::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)->latest('created_at')->latest('id')->first();
        if ($last === null || in_array($last->status, [ConnectorDiscoveryRunStatus::Queued, ConnectorDiscoveryRunStatus::Running], true)) {
            return;
        }

        $hasNew = AdobeProductAttributeSetMembership::withoutWorkspaceScope()
            ->whereIn('adobe_product_attribute_set_id', $this->connected($account)->select('id'))
            ->whereNull('missing_since')->where('first_seen_at', '>', $last->created_at)->exists();
        if (! $hasNew) {
            return;
        }

        try {
            $this->discovery->executeScheduled((string) $account->workspace_id, (string) $account->id);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @return Builder<AdobeProductAttributeSet> */
    private function connected(ConnectorAccount $account): Builder
    {
        return AdobeProductAttributeSet::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)->whereNull('missing_since')->whereNotNull('product_type_id');
    }
}
