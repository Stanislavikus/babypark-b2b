<?php

namespace App\Services\Classification;

use App\Models\ClassificationConnection;
use App\Models\ClassificationDelivery;
use App\Models\ClassificationReceiver;
use App\Models\ConnectorAccount;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorTransportException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Sends what waits: the tree first, then the products, every version in its order. A request without a clear answer is repeated
 * with the same id and the same body. A receipt confirms that the request has arrived and nothing more.
 */
final class ClassificationDispatcher
{
    /** Seconds before the next attempt. After the last one a person is asked once. */
    public const array DELAYS = [60, 300, 900, 3600, 14400];

    private const int MAX_WAIT = 86400;

    private const int PER_RUN = 500;

    /** Seconds of one run. The lock outlives it together with the last request. */
    private const int RUN = 240;

    public function __construct(
        private readonly ClassificationClient $client,
        private readonly ClassificationMessage $message,
        private readonly ClassificationLinks $links,
        private readonly ClassificationQueue $queue,
    ) {}

    /** @return int requests that were sent */
    public function run(ClassificationReceiver $receiver, int $limit = self::PER_RUN): int
    {
        // Two processes never send to one receiver at a time.
        $lock = Cache::lock('classification:'.$receiver->id, self::RUN + 60);
        $end = now()->addSeconds(self::RUN);
        if (! $lock->get()) {
            return 0;
        }
        try {
            $sent = 0;
            $skipped = [];
            while ($sent < $limit && now()->lessThan($end) && ($delivery = $this->next($receiver, $skipped)) !== null) {
                if (! $this->prepare($delivery)) {
                    $skipped[] = (string) $delivery->stream;

                    continue;
                }
                $sent++;
                if (! $this->attempt($receiver, $delivery)) {
                    $skipped[] = (string) $delivery->stream;
                }
            }

            return $sent;
        } finally {
            $lock->release();
        }
    }

    /** @param list<string> $skipped streams that wait for something in this run */
    private function next(ClassificationReceiver $receiver, array $skipped): ?ClassificationDelivery
    {
        // Read again before every request: a person may have switched it off or renewed the connection meanwhile.
        $receiver->refresh();
        $connection = $receiver->connection()->first();
        if (! config('classification.sending') || $receiver->status !== ReceiverStatus::Active || $receiver->environment !== ClassificationProtocol::ENVIRONMENT
            || $connection === null || $receiver->paused_until?->isFuture()) {
            return null;
        }
        $open = ClassificationDelivery::withoutWorkspaceScope()->where('connection_id', $connection->id)
            ->whereIn('status', [DeliveryStatus::Waiting, DeliveryStatus::Failed, DeliveryStatus::Exhausted]);
        // The oldest version of a stream goes first, and one that a person has to look at holds the later ones.
        $head = static fn ($query) => $query->whereNotExists(static fn ($older) => $older->from('classification_deliveries as older')
            ->whereColumn('older.connection_id', 'classification_deliveries.connection_id')->whereColumn('older.stream', 'classification_deliveries.stream')
            ->whereColumn('older.version', '<', 'classification_deliveries.version')
            ->whereIn('older.status', [DeliveryStatus::Waiting->value, DeliveryStatus::Failed->value, DeliveryStatus::Exhausted->value]));
        $due = static fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());

        $tree = (clone $open)->where('stream', ClassificationDelivery::TREE)->where($head)->first();
        if ($tree !== null && $tree->status === DeliveryStatus::Waiting && ! in_array(ClassificationDelivery::TREE, $skipped, true) && ($tree->next_attempt_at === null || ! $tree->next_attempt_at->isFuture())) {
            return $tree->setRelation('connection', $connection);
        }

        // A product may go only when the receiver already has the tree its category belongs to.
        $known = $this->knownTree($connection);

        return (clone $open)->where('status', DeliveryStatus::Waiting)->where('stream', '!=', ClassificationDelivery::TREE)->whereNotIn('stream', $skipped)
            ->where($due)->where($head)
            ->whereExists(static fn ($fact) => $fact->from('product_category_versions')->join('classification_links', 'classification_links.product_id', '=', 'product_category_versions.product_id')
                ->whereColumn('classification_links.id', 'classification_deliveries.link_id')->whereColumn('product_category_versions.version', 'classification_deliveries.version')
                ->where('product_category_versions.tree_version', '<=', $known))
            ->orderBy('created_at')->orderBy('stream')->first()?->setRelation('connection', $connection);
    }

    private function knownTree(ClassificationConnection $connection): int
    {
        return (int) ClassificationDelivery::withoutWorkspaceScope()->where('connection_id', $connection->id)->where('stream', ClassificationDelivery::TREE)
            ->where('status', DeliveryStatus::Received)->max('version');
    }

    /** Checks the pair and writes the body down before the first attempt. */
    private function prepare(ClassificationDelivery $delivery): bool
    {
        if ($delivery->link !== null && ! $this->links->stillHolds($delivery->link)) {
            $this->links->close($delivery->link, 'pair_changed');

            return false;
        }
        if ($delivery->body !== null) {
            return true;
        }
        try {
            return $delivery->update(['body' => $this->message->write($delivery)]);
        } catch (Unsendable $refused) {
            $delivery->update(['status' => DeliveryStatus::Failed, 'reason' => $refused->reason]);

            return false;
        }
    }

    /** @return bool whether the stream may go on in this run */
    private function attempt(ClassificationReceiver $receiver, ClassificationDelivery $delivery): bool
    {
        $account = $receiver->connectorAccount;
        if (! $account instanceof ConnectorAccount || ! $account->is_enabled || blank(((array) $account->credentials)['api_key'] ?? null)) {
            $this->stop($receiver, 'no_access');

            return false;
        }
        // Counted before sending: if this process dies now, the request is known to have been possibly sent.
        $delivery->update(['attempts' => $delivery->attempts + 1, 'next_attempt_at' => null]);
        try {
            $answer = $this->client->send($account, $delivery);
        } catch (ConnectorTransportException) {
            return $this->later($receiver, $delivery, 'no_answer', isReceiverDown: true);
        }

        return $this->settle($receiver, $delivery, $answer);
    }

    private function settle(ClassificationReceiver $receiver, ClassificationDelivery $delivery, ConnectorHttpResult $answer): bool
    {
        $code = $answer->statusCode;
        if ($code === 401 || $code === 403) {
            $this->stop($receiver, 'access_denied');

            return false;
        }
        if ($code === 408 || $code === 429 || $code >= 500) {
            return $this->later($receiver, $delivery, 'http_'.$code, isReceiverDown: $code !== 500, wait: $this->retryAfter($answer));
        }
        if ($code !== 200) {
            return $this->refuse($delivery, 'http_'.$code);
        }
        $receipt = ClassificationReceipt::read($answer->body, $delivery);
        if ($receipt === null) {
            return $this->later($receiver, $delivery, 'bad_receipt', isReceiverDown: false);
        }
        $receiver->update(['failures' => 0, 'paused_until' => null]);

        return match ($receipt->status) {
            'received' => $this->accept($delivery, $receipt),
            'conflict' => $this->refuse($delivery, $receipt->reason, $receipt),
            'rejected_stale' => $this->stale($delivery, $receipt),
        };
    }

    private function accept(ClassificationDelivery $delivery, ClassificationReceipt $receipt): bool
    {
        return DB::transaction(function () use ($delivery, $receipt): bool {
            $this->keep($delivery, DeliveryStatus::Received, $receipt);
            $needed = $receipt->needTreeVersion;
            if ($needed !== null && $needed > $this->knownTree($delivery->connection)) {
                $this->queue->tree($delivery->connection, $needed);
            }

            return true;
        });
    }

    /** The receiver already has a later version. That is normal when we have sent it ourselves, otherwise our data is older than it was. */
    private function stale(ClassificationDelivery $delivery, ClassificationReceipt $receipt): bool
    {
        $sent = (int) ClassificationDelivery::withoutWorkspaceScope()->where('connection_id', $delivery->connection_id)->where('stream', $delivery->stream)
            ->where('status', DeliveryStatus::Received)->max('version');
        if ($receipt->currentVersion > $sent) {
            return $this->refuse($delivery, 'receiver_is_ahead', $receipt);
        }
        $this->keep($delivery, DeliveryStatus::Superseded, $receipt);

        return true;
    }

    private function keep(ClassificationDelivery $delivery, DeliveryStatus $status, ClassificationReceipt $receipt): void
    {
        $delivery->update(['status' => $status, 'reason' => null, 'receipt' => $receipt->fields, 'received_at' => now()]);
    }

    private function refuse(ClassificationDelivery $delivery, string $reason, ?ClassificationReceipt $receipt = null): bool
    {
        $delivery->update(['status' => DeliveryStatus::Failed, 'reason' => $reason, 'receipt' => $receipt?->fields]);

        return false;
    }

    private function later(ClassificationReceiver $receiver, ClassificationDelivery $delivery, string $reason, bool $isReceiverDown, int $wait = 0): bool
    {
        $delay = self::DELAYS[$delivery->attempts - 1] ?? null;
        $next = now()->addSeconds(min(self::MAX_WAIT, max($wait, $delay ?? 0)));
        if ($isReceiverDown) {
            $failures = $receiver->failures + 1;
            $receiver->update(['failures' => $failures, 'paused_until' => $next]);
            if ($failures > count(self::DELAYS)) {
                $this->stop($receiver, 'unreachable');
            }
        }
        $delivery->update($delay === null && ! $isReceiverDown
            ? ['status' => DeliveryStatus::Exhausted, 'reason' => $reason]
            : ['reason' => $reason, 'next_attempt_at' => $next]);

        return false;
    }

    private function stop(ClassificationReceiver $receiver, string $reason): void
    {
        $receiver->update(['status' => ReceiverStatus::Stopped, 'stop_reason' => $reason]);
    }

    /** Seconds or a date, both are allowed by HTTP. */
    private function retryAfter(ConnectorHttpResult $answer): int
    {
        $value = array_change_key_case($answer->headers)['retry-after'][0] ?? null;
        if ($value === null) {
            return 0;
        }
        $time = ctype_digit($value) ? (int) $value : strtotime($value) - time();

        return max(0, $time);
    }
}
