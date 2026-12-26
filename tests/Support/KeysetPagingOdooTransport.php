<?php

namespace Tests\Support;

use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\TransportFailureReason;
use Tests\Support\Odoo\StrictOdooDomain;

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

        if (($method === 'search_read' || $method === 'search_count') && isset($this->catalogsByModel[$model])) {
            if ($method === 'search_read') {
                $this->searchReadCounts[$model] = ($this->searchReadCounts[$model] ?? 0) + 1;
                $attempt = $this->searchReadCounts[$model];

                $failOnAttempt = $this->failSearchReadOnAttempt[$model] ?? null;
                if ($failOnAttempt === $attempt) {
                    $once = array_key_exists($model, $this->failSearchReadConsumed);
                    if (! ($once && $this->failSearchReadConsumed[$model])) {
                        if ($once) {
                            $this->failSearchReadConsumed[$model] = true;
                        }

                        return new ConnectorHttpResult(statusCode: 400, headers: [], body: '{"error":"forced test failure"}');
                    }
                }
            }

            $domain = is_array($payload['domain'] ?? null) ? $payload['domain'] : [];

            try {
                StrictOdooDomain::assertValid($domain);
            } catch (\InvalidArgumentException) {
                return new ConnectorHttpResult(statusCode: 500, headers: [], body: '{"error":"invalid domain"}');
            }

            $limit = is_int($payload['limit'] ?? null) ? $payload['limit'] : PHP_INT_MAX;
            $order = is_string($payload['order'] ?? null) ? $payload['order'] : 'id asc';
            $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : null;

            $rows = $this->filterCatalog($this->catalogsByModel[$model], $domain, $order, $limit, $model);

            if ($method === 'search_count') {
                return new ConnectorHttpResult(
                    statusCode: 200,
                    headers: [],
                    body: json_encode(count($rows), JSON_THROW_ON_ERROR),
                );
            }

            if ($fields !== null) {
                $rows = array_map(fn (array $row): array => $this->projectFields($row, $fields), $rows);
            }

            return new ConnectorHttpResult(
                statusCode: 200,
                headers: [],
                body: json_encode($rows, JSON_THROW_ON_ERROR),
            );
        }

        if ($method === 'read' && isset($this->catalogsByModel[$model])) {
            $ids = $payload['ids'] ?? [];
            if (! is_array($ids)) {
                $ids = [];
            }

            $idSet = array_fill_keys(array_map(intval(...), $ids), true);
            $catalog = $this->catalogsByModel[$model];
            $rows = array_values(array_filter(
                $catalog,
                fn (array $row): bool => isset($idSet[(int) ($row['id'] ?? 0)]),
            ));

            $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : null;
            if ($fields !== null) {
                $rows = array_map(fn (array $row): array => $this->projectFields($row, $fields), $rows);
            }

            return new ConnectorHttpResult(
                statusCode: 200,
                headers: [],
                body: json_encode($rows, JSON_THROW_ON_ERROR),
            );
        }

        return new ConnectorHttpResult(statusCode: 200, headers: [], body: '[]');
    }

    /**
     * @param  list<array<string, mixed>>  $catalog
     * @param  array<int, mixed>  $domain
     * @return list<array<string, mixed>>
     */
    private function filterCatalog(array $catalog, array $domain, string $order, int $limit, string $model): array
    {
        $templatesById = [];
        if ($model === 'product.product') {
            $templateCatalog = $this->catalogsByModel['product.template'] ?? [];
            foreach ($templateCatalog as $template) {
                if (isset($template['id']) && is_int($template['id'])) {
                    $templatesById[$template['id']] = $template;
                }
            }
        }

        $filtered = array_values(array_filter(
            $catalog,
            fn (array $row): bool => StrictOdooDomain::evaluate($domain, $row, $templatesById),
        ));

        $sorted = $this->sortRows($filtered, $order);

        return array_slice($sorted, 0, $limit);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortRows(array $rows, string $order): array
    {
        $parts = array_map(trim(...), explode(',', $order));
        $specs = [];
        foreach ($parts as $part) {
            $segments = preg_split('/\s+/', $part) ?: [];
            if ($segments === []) {
                continue;
            }

            $field = $segments[0];
            $direction = strtolower($segments[1] ?? 'asc');
            $specs[] = [$field, $direction];
        }

        usort($rows, function (array $a, array $b) use ($specs): int {
            foreach ($specs as [$field, $direction]) {
                $cmp = strcmp((string) ($a[$field] ?? ''), (string) ($b[$field] ?? ''));
                if ($field === 'id') {
                    $cmp = ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
                }

                if ($cmp !== 0) {
                    return $direction === 'desc' ? -$cmp : $cmp;
                }
            }

            return 0;
        });

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function projectFields(array $row, array $fields): array
    {
        $projected = [];
        foreach ($fields as $field) {
            if (is_string($field) && array_key_exists($field, $row)) {
                $projected[$field] = $row[$field];
            }
        }

        if (isset($row['id'])) {
            $projected['id'] = $row['id'];
        }

        return $projected;
    }
}
