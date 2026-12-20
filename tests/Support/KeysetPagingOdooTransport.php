<?php

namespace Tests\Support;

use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\TransportFailureReason;

final class KeysetPagingOdooTransport extends FakeOdooTransport
{
    /**
     * @param  array<string, list<array<string, mixed>>>  $catalogsByModel
     */
    /** @var array<string, int> */
    private array $searchReadCounts = [];

    /** @var array<string, int> */
    private array $failSearchReadOnAttempt = [];

    /** @var array<string, bool> */
    private array $failSearchReadConsumed = [];

    public function __construct(
        private array $catalogsByModel = [],
    ) {}

    public function failSearchReadForModelOnAttempt(string $model, int $attempt, bool $once = false): void
    {
        $this->failSearchReadOnAttempt[$model] = $attempt;
        if ($once) {
            $this->failSearchReadConsumed[$model] = false;
        } else {
            unset($this->failSearchReadConsumed[$model]);
        }
    }

    public function send(#[\SensitiveParameter] ConnectorOutboundRequest $request): ConnectorHttpResult
    {
        $body = (string) $request->request->getBody();
        $this->recorded[] = [
            'request' => $request->request,
            'body' => $body,
        ];

        if ($this->responses !== []) {
            return parent::send($request);
        }

        $path = $request->request->getUri()->getPath();
        if (! preg_match('#/json/2/([^/]+)/([^/]+)$#', $path, $matches)) {
            throw new ConnectorTransportException(TransportFailureReason::ConnectionFailed);
        }

        $model = $matches[1];
        $method = $matches[2];
        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        if ($method === 'search_read' && isset($this->catalogsByModel[$model])) {
            $this->searchReadCounts[$model] = ($this->searchReadCounts[$model] ?? 0) + 1;
            $attempt = $this->searchReadCounts[$model];

            $failOnAttempt = $this->failSearchReadOnAttempt[$model] ?? null;
            if ($failOnAttempt === $attempt) {
                $once = array_key_exists($model, $this->failSearchReadConsumed);
                if ($once && $this->failSearchReadConsumed[$model]) {
                    // One-shot failure already used for this model.
                } else {
                    if ($once) {
                        $this->failSearchReadConsumed[$model] = true;
                    }

                    return new ConnectorHttpResult(statusCode: 400, headers: [], body: '{"error":"forced test failure"}');
                }
            }

            $domain = is_array($payload['domain'] ?? null) ? $payload['domain'] : [];
            $limit = is_int($payload['limit'] ?? null) ? $payload['limit'] : 200;
            $rows = $this->sliceCatalog($this->catalogsByModel[$model], $domain, $limit);

            return new ConnectorHttpResult(
                statusCode: 200,
                headers: [],
                body: json_encode($rows, JSON_THROW_ON_ERROR),
            );
        }

        if ($method === 'read') {
            return new ConnectorHttpResult(statusCode: 200, headers: [], body: '[]');
        }

        return new ConnectorHttpResult(statusCode: 200, headers: [], body: '[]');
    }

    /**
     * @param  list<array<string, mixed>>  $catalog
     * @param  array<int, mixed>  $domain
     * @return list<array<string, mixed>>
     */
    private function sliceCatalog(array $catalog, array $domain, int $limit): array
    {
        $sorted = $catalog;
        usort($sorted, function (array $a, array $b): int {
            $writeCompare = strcmp((string) ($a['write_date'] ?? ''), (string) ($b['write_date'] ?? ''));

            if ($writeCompare !== 0) {
                return $writeCompare;
            }

            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        });

        $filtered = array_values(array_filter(
            $sorted,
            fn (array $row): bool => $this->rowMatchesDomain($row, $domain),
        ));

        return array_slice($filtered, 0, $limit);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<int, mixed>  $domain
     */
    private function rowMatchesDomain(array $row, array $domain): bool
    {
        if ($domain === []) {
            return true;
        }

        if (count($domain) === 3 && is_string($domain[0]) && $domain[0] === 'write_date' && $domain[1] === '>=') {
            return strcmp((string) ($row['write_date'] ?? ''), (string) $domain[2]) >= 0;
        }

        if (count($domain) === 3 && $domain[0] === 'id' && $domain[1] === '>') {
            return ((int) ($row['id'] ?? 0)) > (int) $domain[2];
        }

        if (($domain[0] ?? null) === '|' && count($domain) === 5 && ($domain[2] ?? null) === '&') {
            $writeDate = (string) ($row['write_date'] ?? '');
            $id = (int) ($row['id'] ?? 0);
            $greaterWrite = $domain[1];
            $eqWrite = $domain[3];
            $eqId = $domain[4];

            $matchesGreater = is_array($greaterWrite)
                && ($greaterWrite[0] ?? null) === 'write_date'
                && ($greaterWrite[1] ?? null) === '>'
                && $writeDate > (string) $greaterWrite[2];

            $matchesEqual = is_array($eqWrite) && is_array($eqId)
                && ($eqWrite[0] ?? null) === 'write_date'
                && ($eqWrite[1] ?? null) === '='
                && ($eqId[0] ?? null) === 'id'
                && ($eqId[1] ?? null) === '>'
                && $writeDate === (string) ($eqWrite[2] ?? '')
                && $id > (int) ($eqId[2] ?? 0);

            return $matchesGreater || $matchesEqual;
        }

        return false;
    }
}
