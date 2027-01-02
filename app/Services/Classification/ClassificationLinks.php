<?php

namespace App\Services\Classification;

use App\Models\ClassificationDelivery;
use App\Models\ClassificationLink;
use App\Models\ClassificationReceiver;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\User;
use App\Services\Catalog\Classification\CategoryHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pairs of our products and the cards of a receiver. A pair comes only from the record of the source, never from a name or a code,
 * and a changed pair is a new link: an id of a link is never used again.
 */
final class ClassificationLinks
{
    public function __construct(private readonly CategoryHistory $history, private readonly ClassificationQueue $queue) {}

    /**
     * @param  list<int>  $productIds
     * @return array{opened: int, skipped: int} skipped are products already linked or without a card in the source
     */
    public function open(User $actor, ClassificationReceiver $receiver, array $productIds): array
    {
        $opened = 0;
        foreach (array_unique($productIds) as $productId) {
            $opened += (int) DB::transaction(fn (): bool => $this->openOne($actor, $receiver, (int) $productId));
        }

        return ['opened' => $opened, 'skipped' => count(array_unique($productIds)) - $opened];
    }

    private function openOne(User $actor, ClassificationReceiver $receiver, int $productId): bool
    {
        $connection = $receiver->connection()->lockForUpdate()->first();
        $product = Product::withoutWorkspaceScope()->where('workspace_id', $receiver->workspace_id)->whereKey($productId)->lockForUpdate()->first();
        $record = $product === null ? null : $this->records($receiver)->where('product_id', $productId)->first();
        $templateId = $record === null ? 0 : (int) $record->external_id;
        if ($connection === null || $templateId < 1 || $templateId > ClassificationProtocol::MAX_NUMBER) {
            return false;
        }
        $isTaken = ClassificationLink::withoutWorkspaceScope()->where('receiver_id', $receiver->id)->where('is_open', true)
            ->where(static fn ($query) => $query->where('product_id', $productId)->orWhere('template_id', $templateId))->exists();
        if ($isTaken) {
            return false;
        }
        $this->history->begin($product);
        // The unique keys of the table stop a second link made at the same moment.
        $link = ClassificationLink::withoutWorkspaceScope()->create(['workspace_id' => $receiver->workspace_id, 'receiver_id' => $receiver->id,
            'product_id' => $productId, 'source_record_id' => $record->id, 'template_id' => $templateId, 'opened_by' => $actor->id]);
        $this->queue->assignment($connection, $link, $this->history->current($product));

        return true;
    }

    /** The record of the source still says the same about this very pair. */
    public function stillHolds(ClassificationLink $link): bool
    {
        $record = $link->is_open ? $this->records($link->receiver)->whereKey($link->source_record_id)->first() : null;

        return $record !== null && (int) $record->product_id === $link->product_id && (int) $record->external_id === $link->template_id;
    }

    public function close(ClassificationLink $link, string $reason): void
    {
        DB::transaction(static function () use ($link, $reason): void {
            $link->update(['is_open' => null, 'close_reason' => $reason, 'closed_at' => now()]);
            ClassificationDelivery::withoutWorkspaceScope()->where('link_id', $link->id)->whereNotIn('status', [DeliveryStatus::Received, DeliveryStatus::Superseded])
                ->update(['status' => DeliveryStatus::Superseded, 'reason' => 'link_closed']);
        });
    }

    /** Called in the transaction that has given the record to another product or card, or has removed it. */
    public function recordChanged(SourceRecord $record): void
    {
        foreach (ClassificationLink::withoutWorkspaceScope()->where('source_record_id', $record->id)->where('is_open', true)->get() as $link) {
            if (! $this->stillHolds($link)) {
                $this->close($link, 'pair_changed');
            }
        }
    }

    private function records(ClassificationReceiver $receiver): Builder
    {
        return SourceRecord::withoutWorkspaceScope()->where('workspace_id', $receiver->workspace_id)->where('data_source_id', $receiver->data_source_id)
            ->where('external_model', 'product.template')->whereNotNull('product_id');
    }
}
