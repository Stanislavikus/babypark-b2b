<?php

namespace App\Services\Classification;

use App\Models\ClassificationConnection;
use App\Models\ClassificationDelivery;
use App\Models\ClassificationLink;
use App\Models\ClassificationReceiver;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\Classification\CatalogueHistory;
use App\Services\Catalog\Classification\CategoryHistory;
use App\Services\Sources\Odoo\OdooConnectorAccess;
use App\Services\Sources\Odoo\OdooSourceSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** What a person does with a receiver of categories: gives access, switches on and off, renews the connection after a recovery. */
final class ClassificationReceivers
{
    public function __construct(
        private readonly OdooConnectorAccess $access,
        private readonly CatalogueHistory $catalogue,
        private readonly CategoryHistory $history,
        private readonly ClassificationQueue $queue,
    ) {}

    public function of(DataSource $source): ?ClassificationReceiver
    {
        return ClassificationReceiver::withoutWorkspaceScope()->where('data_source_id', $source->id)->first();
    }

    /** Access of its own, apart from names and statuses: a refused key of one exchange does not stop the other. Nothing is sent. */
    public function giveAccess(User $actor, DataSource $source, string $apiKey): ClassificationReceiver
    {
        $this->allow($actor, $source);

        return DB::transaction(function () use ($source, $apiKey): ClassificationReceiver {
            $reader = ConnectorAccount::withoutWorkspaceScope()->findOrFail(OdooSourceSettings::from($source)->connectorAccountId);
            $receiver = $this->of($source) ?? new ClassificationReceiver(['workspace_id' => $source->workspace_id, 'data_source_id' => $source->id, 'environment' => ClassificationProtocol::ENVIRONMENT, 'status' => ReceiverStatus::Off]);
            $account = $receiver->connectorAccount ?? new ConnectorAccount(['workspace_id' => $source->workspace_id, 'connector_definition_id' => $reader->connector_definition_id,
                'name' => $reader->name.' · categories', 'auth_profile' => 'api_key', 'is_enabled' => true]);
            $account->base_url = $reader->base_url;
            $account->settings = [...(array) $account->settings, 'role' => 'classification', 'odoo_db' => ((array) $reader->settings)['odoo_db'] ?? null];
            $account->credentials = ['api_key' => $apiKey];
            $account->save();
            $receiver->fill(['connector_account_id' => $account->id])->save();
            if ($receiver->connection()->doesntExist()) {
                $this->connect($receiver);
            }

            return $receiver->refresh();
        });
    }

    public function switchOn(User $actor, ClassificationReceiver $receiver): void
    {
        $this->allow($actor, $receiver->dataSource);
        if ($receiver->connectorAccount === null || $receiver->connection()->doesntExist()) {
            throw ValidationException::withMessages(['receiver' => __('classification.errors.no_access')]);
        }
        DB::transaction(function () use ($receiver): void {
            $this->skipPassed($receiver->connection()->lockForUpdate()->firstOrFail());
            $receiver->update(['status' => ReceiverStatus::Active, 'stop_reason' => null, 'failures' => 0, 'paused_until' => null]);
        });
    }

    public function switchOff(User $actor, ClassificationReceiver $receiver): void
    {
        $this->allow($actor, $receiver->dataSource);
        $receiver->update(['status' => ReceiverStatus::Off, 'stop_reason' => null]);
    }

    /** The same requests once more, after a person has looked at the cause. */
    public function repeat(User $actor, ClassificationReceiver $receiver): int
    {
        $this->allow($actor, $receiver->dataSource);

        return ClassificationDelivery::withoutWorkspaceScope()->where('connection_id', $receiver->connection?->id)->whereIn('status', [DeliveryStatus::Failed, DeliveryStatus::Exhausted])
            ->update(['status' => DeliveryStatus::Waiting, 'attempts' => 0, 'next_attempt_at' => null]);
    }

    /**
     * After a copy or a database was restored. The old connection is not valid any more, the links and the versions stay, and
     * everything is sent once more from the current state. Sending stays off until a person switches it on.
     */
    public function renew(User $actor, ClassificationReceiver $receiver): ClassificationConnection
    {
        $this->allow($actor, $receiver->dataSource);

        return DB::transaction(function () use ($receiver): ClassificationConnection {
            $old = $receiver->connection()->lockForUpdate()->firstOrFail();
            $old->update(['is_open' => null, 'closed_at' => now()]);
            ClassificationDelivery::withoutWorkspaceScope()->where('connection_id', $old->id)->whereNotIn('status', [DeliveryStatus::Received, DeliveryStatus::Superseded])
                ->update(['status' => DeliveryStatus::Superseded, 'reason' => 'connection_renewed']);
            $receiver->update(['status' => ReceiverStatus::Off, 'stop_reason' => null, 'failures' => 0, 'paused_until' => null]);

            return $this->connect($receiver);
        });
    }

    private function connect(ClassificationReceiver $receiver): ClassificationConnection
    {
        $connection = ClassificationConnection::withoutWorkspaceScope()->create(['workspace_id' => $receiver->workspace_id, 'receiver_id' => $receiver->id]);
        $tree = $this->catalogue->catalogue((string) $receiver->workspace_id)->tree_version;
        if ($tree > 0) {
            $this->queue->tree($connection, $tree);
        }
        foreach (ClassificationLink::withoutWorkspaceScope()->where('receiver_id', $receiver->id)->where('is_open', true)->lazyById(200) as $link) {
            $this->queue->assignment($connection, $link, $this->history->current((new Product)->forceFill(['id' => $link->product_id])));
        }

        return $connection;
    }

    /**
     * What changed during a pause goes as its last state. A request that may have reached the receiver is still repeated first.
     * The receiver sees a gap in the numbers, so the two sides have to be compared again.
     */
    private function skipPassed(ClassificationConnection $connection): void
    {
        $waiting = ClassificationDelivery::withoutWorkspaceScope()->where('connection_id', $connection->id)->where('status', DeliveryStatus::Waiting)->whereNull('body');
        $last = (clone $waiting)->groupBy('stream')->selectRaw('stream, max(version) as last_version')->pluck('last_version', 'stream');
        $skipped = 0;
        foreach ((clone $waiting)->get(['id', 'stream', 'version']) as $delivery) {
            if ($delivery->version < (int) $last[$delivery->stream]) {
                $skipped += (int) $delivery->update(['status' => DeliveryStatus::Superseded, 'reason' => 'paused']);
            }
        }
        if ($skipped > 0) {
            $connection->update(['reconciled_at' => null]);
        }
    }

    private function allow(User $actor, DataSource $source): void
    {
        $this->access->assertCanManage($actor, $source->workspace()->firstOrFail());
    }
}
