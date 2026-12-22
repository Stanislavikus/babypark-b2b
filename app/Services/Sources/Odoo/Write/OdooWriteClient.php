<?php

namespace App\Services\Sources\Odoo\Write;

use App\Models\ConnectorAccount;
use App\Services\Sources\Odoo\Exceptions\OdooAuthException;
use App\Services\Sources\Odoo\Exceptions\OdooBadRequestException;
use App\Services\Sources\Odoo\Exceptions\OdooClientException;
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

final class OdooWriteClient
{
    public const MODEL_PRODUCT_TEMPLATE = 'product.template';

    public const METHOD_SET_NAME = 'bp_saas_set_name';

    public const METHOD_SET_STATUS = 'bp_saas_set_status';

    private const int MAX_RESPONSE_BODY_BYTES = 2 * 1024 * 1024;

    private const array ALLOWED_METHODS = [
        self::METHOD_SET_NAME,
        self::METHOD_SET_STATUS,
    ];

    private const array RETRY_DELAYS = [1, 3];

    public function __construct(
        private readonly ConnectorHttpTransport $transport,
    ) {}

    /**
     * @param  array<string, mixed>  $body
     */
    public function call(
        ConnectorAccount $account,
        string $method,
        #[\SensitiveParameter] array $body,
        ?string $odooDatabase = null,
    ): OdooWriteClientCallResult {
        $this->assertAllowed($method, $body);

        $retryIndex = 0;
        $delays = self::RETRY_DELAYS;
        $attempts = 0;

        while (true) {
            $attempts++;

            try {
                $decoded = $this->sendOnce($account, $method, $body, $odooDatabase);

                return new OdooWriteClientCallResult(
                    decoded: $decoded,
                    attempts: $attempts,
                );
            } catch (OdooTransientException $exception) {
                if ($retryIndex >= count($delays)) {
                    throw new OdooWriteCallException(
                        attempts: $attempts,
                        failureReason: 'transport',
                        message: $exception->getMessage(),
                        previous: $exception,
                    );
                }

                $sleep = $exception->retryAfterSeconds ?? $delays[$retryIndex];
                $sleep = min(max($sleep, 1), 10);
                $retryIndex++;
                sleep($sleep);
            } catch (OdooWriteCallException $exception) {
                throw $exception;
            } catch (OdooClientException $exception) {
                $classified = (new OdooWriteFailureClassifier)->classify($exception);

                throw new OdooWriteCallException(
                    attempts: $attempts,
                    failureReason: $classified['reason'],
                    message: $exception->getMessage(),
                    httpStatus: $classified['http_status'],
                    previous: $exception,
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function assertAllowed(string $method, array $body): void
    {
        if (! in_array($method, self::ALLOWED_METHODS, true)) {
            throw new InvalidArgumentException(sprintf('Odoo write method "%s" is not allowed.', $method));
        }

        $ids = $body['ids'] ?? null;

        if (! is_array($ids)) {
            throw new InvalidArgumentException('Odoo write requires ids array.');
        }

        foreach ($ids as $id) {
            if (! is_int($id)) {
                throw new InvalidArgumentException('Odoo write ids must be integers.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<int|string, mixed>
     */
    private function sendOnce(
        ConnectorAccount $account,
        string $method,
        #[\SensitiveParameter] array $body,
        ?string $odooDatabase,
    ): array {
        $credentials = is_array($account->credentials) ? $account->credentials : [];
        $apiKey = $credentials['api_key'] ?? null;

        if (! is_string($apiKey) || $apiKey === '') {
            throw new OdooAuthException(__('odoo.write.errors.missing_api_key'));
        }

        $baseUrl = rtrim((string) $account->base_url, '/');
        $url = sprintf('%s/json/2/%s/%s', $baseUrl, self::MODEL_PRODUCT_TEMPLATE, $method);

        $settings = is_array($account->settings) ? $account->settings : [];
        $database = $odooDatabase ?? ($settings['odoo_db'] ?? null);

        try {
            $encodedBody = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new OdooProtocolException('Failed to encode Odoo write request body.', previous: $exception);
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
            throw new OdooAuthException(__('odoo.write.errors.auth_failed'));
        }

        if ($statusCode === 403) {
            throw new OdooForbiddenException(__('odoo.write.errors.forbidden'));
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
            Log::warning('Odoo write response unexpectedly contained credential material.');
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new OdooProtocolException('Odoo returned invalid JSON.');
        }

        if (! is_array($decoded)) {
            throw new OdooProtocolException('Odoo returned a non-object JSON response.');
        }

        return $decoded;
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
