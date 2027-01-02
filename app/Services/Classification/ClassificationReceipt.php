<?php

namespace App\Services\Classification;

use App\Models\ClassificationDelivery;

/** A well formed answer about exactly this request. Anything else is no answer, and the result of the request stays unknown. */
final readonly class ClassificationReceipt
{
    private function __construct(public string $status, public ?int $currentVersion, public ?string $reason, public ?int $needTreeVersion, public array $fields) {}

    public static function read(string $body, ClassificationDelivery $delivery): ?self
    {
        if (strlen($body) > ClassificationProtocol::MAX_RECEIPT_BYTES || ! mb_check_encoding($body, 'UTF-8')) {
            return null;
        }
        $fields = json_decode($body, true);
        // A repeated key would be lost silently by the parser. The values of a receipt never hold a quotation mark.
        if (! is_array($fields) || array_is_list($fields) || preg_match_all('/"[^"]*"\s*:/', $body) !== count($fields)) {
            return null;
        }
        $version = $delivery->isTree() ? 'tree_version' : 'assignment_version';
        if (($fields['request_id'] ?? null) !== (string) $delivery->id || ($fields['receiver_id'] ?? null) !== (string) $delivery->connection->receiver_id || ($fields[$version] ?? null) !== $delivery->version) {
            return null;
        }
        $status = $fields['status'] ?? null;
        $more = array_diff_key($fields, array_flip(['request_id', 'receiver_id', $version, 'status']));
        $isNumber = static fn (mixed $value): bool => is_int($value) && $value >= 1 && $value <= ClassificationProtocol::MAX_NUMBER;
        $isGood = match ($status) {
            'received' => $more === [] || (! $delivery->isTree() && array_keys($more) === ['need_tree_version'] && $isNumber($more['need_tree_version'])),
            'rejected_stale' => array_keys($more) === ['current_version'] && $isNumber($more['current_version']) && $more['current_version'] > $delivery->version,
            'conflict' => array_keys($more) === ['reason'] && in_array($more['reason'], ['request_id_conflict', 'version_conflict'], true),
            default => false,
        };

        return $isGood ? new self($status, $more['current_version'] ?? null, $more['reason'] ?? null, $more['need_tree_version'] ?? null, $fields) : null;
    }
}
