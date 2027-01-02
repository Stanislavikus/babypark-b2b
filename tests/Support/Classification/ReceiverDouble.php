<?php

namespace Tests\Support\Classification;

use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\TransportFailureReason;

/**
 * An imitation of the receiver by the agreed rules: access, then the id of the request, then the version of the fact. It is written
 * from the contract and not from the sender, and it proves nothing about a real Odoo.
 */
final class ReceiverDouble implements ConnectorHttpTransport
{
    /** @var list<array{method: string, body: string, answer: string}> */
    public array $log = [];

    /** @var array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> request => method, body, receipt */
    public array $requests = [];

    /** @var array<string, mixed>|null */
    public ?array $tree = null;

    /** @var array<string, array<string, mixed>> link => last fact */
    public array $facts = [];

    /** @var list<\Closure(string): ConnectorHttpResult|string|int> what happens to the next requests: "lost before", "lost after", a code or an answer */
    public array $next = [];

    /** @param array<string, int> $pairs link => card, set up by a person on that side */
    public function __construct(public string $connectionId = '', public array $pairs = [], public string $key = 'key') {}

    public function send(#[\SensitiveParameter] ConnectorOutboundRequest $request): ConnectorHttpResult
    {
        $method = basename($request->request->getUri()->getPath());
        $body = (string) $request->request->getBody();
        $event = array_shift($this->next);
        if ($event === 'lost before') {
            $this->log[] = ['method' => $method, 'body' => $body, 'answer' => $event];
            throw new ConnectorTransportException(TransportFailureReason::Timeout);
        }
        if (is_int($event)) {
            $this->log[] = ['method' => $method, 'body' => $body, 'answer' => (string) $event];

            return new ConnectorHttpResult($event, ['Retry-After' => ['7200']], '<html>');
        }
        $answer = $this->answer($method, $body, $request->request->getHeaderLine('Authorization'));
        if ($event instanceof \Closure) {
            $answer = new ConnectorHttpResult(200, [], $event($answer->body));
        }
        $this->log[] = ['method' => $method, 'body' => $body, 'answer' => $event === 'lost after' ? $event : $answer->body];
        if ($event === 'lost after') {
            throw new ConnectorTransportException(TransportFailureReason::Timeout);
        }

        return $answer;
    }

    private function answer(string $method, string $body, string $authorization): ConnectorHttpResult
    {
        $isTree = $method === 'receive_tree';
        $fields = json_decode($body, true);
        if ($authorization !== 'bearer '.$this->key || ($fields['connection_id'] ?? null) !== $this->connectionId) {
            return new ConnectorHttpResult(403, [], '');
        }
        if (! JsonSchema::accepts($isTree ? 'tree' : 'assignment', $body) || strlen($body) > ($isTree ? 4 * 1024 * 1024 : 16 * 1024)) {
            return new ConnectorHttpResult(422, [], '');
        }
        if (! $isTree && ($this->pairs[$fields['link_id']] ?? null) !== $fields['template_id']) {
            return new ConnectorHttpResult(403, [], '');
        }
        $known = $this->requests[$fields['request_id']] ?? null;
        $version = $isTree ? 'tree_version' : 'assignment_version';
        $receipt = ['request_id' => $fields['request_id'], 'receiver_id' => $fields['receiver_id'], $version => $fields[$version]];
        if ($known !== null) {
            return $this->ok([$known[0], $known[1]] == [$method, $fields] ? $known[2] : [...$receipt, 'status' => 'conflict', 'reason' => 'request_id_conflict']);
        }
        $last = $isTree ? $this->tree : ($this->facts[$fields['link_id']] ?? null);
        $fact = static function (array $row): array {
            unset($row['request_id'], $row['batch_id'], $row['connection_id']);
            if (isset($row['categories'])) {
                $row['categories'] = array_column($row['categories'], null, 'id');
                ksort($row['categories']);
            }

            return $row;
        };
        $receipt += match (true) {
            $last !== null && $fields[$version] < $last[$version] => ['status' => 'rejected_stale', 'current_version' => $last[$version]],
            $last !== null && $fields[$version] === $last[$version] && $fact($fields) != $fact($last) => ['status' => 'conflict', 'reason' => 'version_conflict'],
            ! $isTree && $fields['required_tree_version'] > ($this->tree['tree_version'] ?? 0) => ['status' => 'received', 'need_tree_version' => $fields['required_tree_version']],
            default => ['status' => 'received'],
        };
        if ($receipt['status'] === 'received') {
            $isTree ? $this->tree = $fields : $this->facts[$fields['link_id']] = $fields;
        }
        $this->requests[$fields['request_id']] = [$method, $fields, $receipt];

        return $this->ok($receipt);
    }

    /** @param array<string, mixed> $receipt */
    private function ok(array $receipt): ConnectorHttpResult
    {
        return new ConnectorHttpResult(200, [], json_encode($receipt, JSON_THROW_ON_ERROR));
    }
}
