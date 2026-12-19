<?php

namespace App\Services\Sources\Odoo;

use App\Models\ConnectorAccount;
use App\Services\Sources\Odoo\Exceptions\OdooAuthException;
use App\Services\Sources\Odoo\Exceptions\OdooBadRequestException;
use App\Services\Sources\Odoo\Exceptions\OdooForbiddenException;
use App\Services\Sources\Odoo\Exceptions\OdooNotFoundException;
use App\Services\Sources\Odoo\Exceptions\OdooProtocolException;
use App\Services\Sources\Odoo\Exceptions\OdooTransientException;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\ConnectorTransportLimits;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;

final class OdooJson2Client
{
    private const int MAX_RESPONSE_BODY_BYTES = 2 * 1024 * 1024;

    private const array RETRY_DELAYS = [1, 3];

    public function __construct(
        private readonly ConnectorHttpTransport $transport,
        private readonly OdooFieldAllowlist $fieldAllowlist,
    ) {}

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $fieldMap
     * @return array<int|string, mixed>
     */
    public function call(
        ConnectorAccount $account,
        string $model,
        string $method,
        #[\SensitiveParameter] array $body,
        ?string $odooDatabase = null,
        array $fieldMap = [],
    ): array {
        $this->fieldAllowlist->assertMethodAllowed($method);
        $this->assertBodyShape($method, $body);

        if (isset($body['fields']) && is_array($body['fields'])) {
            $this->fieldAllowlist->assertFieldsAllowed($model, array_values($body['fields']), $fieldMap);
        }

        $attempt = 0;
        $delays = self::RETRY_DELAYS;

        while (true) {
            try {
                return $this->sendOnce($account, $model, $method, $body, $odooDatabase, $fieldMap);
            } catch (OdooTransientException $exception) {
                if ($attempt >= count($delays)) {
                    throw $exception;
                }

                $sleep = $exception->retryAfterSeconds ?? $delays[$attempt];
                $sleep = min(max($sleep, 1), 10);
                $attempt++;
                sleep($sleep);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $fieldMap
     * @return array<int|string, mixed>
     */
    private function sendOnce(
        ConnectorAccount $account,
        string $model,
        string $method,
        #[\SensitiveParameter] array $body,
        ?string $odooDatabase,
        array $fieldMap,
    ): array {
        $credentials = is_array($account->credentials) ? $account->credentials : [];
        $apiKey = $credentials['api_key'] ?? null;

        if (! is_string($apiKey) || $apiKey === '') {
            throw new OdooAuthException('Odoo API key is missing.');
        }

        $baseUrl = rtrim((string) $account->base_url, '/');
        $url = sprintf('%s/json/2/%s/%s', $baseUrl, $model, $method);

        $settings = is_array($account->settings) ? $account->settings : [];
        $database = $odooDatabase ?? ($settings['odoo_db'] ?? null);

        try {
            $encodedBody = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new OdooProtocolException('Failed to encode Odoo request body.', previous: $exception);
        }

        $headers = [
            'Authorization' => 'bearer '.$apiKey,
            'Content-Type' => 'application/json; charset=utf-8',
            'User-Agent' => 'babypark-b2b/'.config('app.version', 'dev'),
        ];

        if (is_string($database) && $database !== '') {
            $headers['X-Odoo-Database'] = $database;
        }

        $request = new Request('POST', $url, $headers, $encodedBody);

        try {
            $result = $this->transport->send(new ConnectorOutboundRequest(
                $request,
                new ConnectorTransportLimits(
                    connectTimeoutSeconds: 5.0,
                    totalTimeoutSeconds: 30.0,
                    maxResponseBodyBytes: self::MAX_RESPONSE_BODY_BYTES,
                ),
            ));
        } catch (ConnectorTransportException) {
            throw new OdooTransientException('Odoo transport failed.');
        }

        return $this->decodeResponse($result->statusCode, $result->headers, $result->body, $apiKey);
    }

    /**
     * @param  array<string, list<string>>  $headers
     * @return array<int|string, mixed>
     */
    private function decodeResponse(int $statusCode, array $headers, string $body, #[\SensitiveParameter] string $apiKey): array
    {
        if ($statusCode === 401) {
            throw new OdooAuthException('Odoo authentication failed.');
        }

        if ($statusCode === 403) {
            throw new OdooForbiddenException('Odoo access forbidden.');
        }

        if ($statusCode === 404) {
            throw new OdooNotFoundException('Odoo endpoint was not found.');
        }

        if ($statusCode === 400 || $statusCode === 422) {
            throw new OdooBadRequestException('Odoo rejected the request.');
        }

        if ($statusCode === 429 || $statusCode >= 500) {
            $retryAfter = $this->retryAfterSeconds($headers);

            throw new OdooTransientException(
                sprintf('Odoo returned HTTP %d.', $statusCode),
                retryAfterSeconds: $retryAfter,
            );
        }

        if ($statusCode !== 200) {
            throw new OdooProtocolException(sprintf('Unexpected Odoo HTTP status %d.', $statusCode));
        }

        if (str_contains($body, $apiKey)) {
            Log::warning('Odoo response unexpectedly contained credential material.');
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new OdooProtocolException('Odoo returned invalid JSON.');
        }

        if (is_int($decoded)) {
            return ['result' => $decoded];
        }

        if (! is_array($decoded)) {
            throw new OdooProtocolException('Odoo returned a non-object JSON response.');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function assertBodyShape(string $method, array $body): void
    {
        if (in_array($method, ['search_read', 'read'], true)) {
            $fields = $body['fields'] ?? null;

            if (! is_array($fields) || $fields === []) {
                throw new InvalidArgumentException(sprintf('Odoo %s requires a non-empty fields list.', $method));
            }
        }

        if ($method === 'read') {
            $ids = $body['ids'] ?? null;

            if (! is_array($ids) || $ids === []) {
                throw new InvalidArgumentException('Odoo read requires a non-empty ids list.');
            }
        }

        if (in_array($method, ['search', 'search_count'], true) && array_key_exists('fields', $body)) {
            throw new InvalidArgumentException(sprintf('Odoo %s must not include fields.', $method));
        }
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    private function retryAfterSeconds(array $headers): ?int
    {
        $values = $headers['Retry-After'] ?? $headers['retry-after'] ?? [];

        if ($values === []) {
            return null;
        }

        $raw = $values[0] ?? null;

        if (! is_string($raw) && ! is_numeric($raw)) {
            return null;
        }

        $seconds = (int) $raw;

        return $seconds > 0 ? $seconds : null;
    }
}
