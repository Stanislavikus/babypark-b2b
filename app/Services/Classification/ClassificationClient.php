<?php

namespace App\Services\Classification;

use App\Models\ClassificationDelivery;
use App\Models\ConnectorAccount;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportLimits;
use GuzzleHttp\Psr7\Request;

/**
 * The two calls of the exchange and nothing else, with the same transport as the names. One attempt: repeating belongs to the
 * dispatcher, which keeps the body and its id.
 */
final class ClassificationClient
{
    /** A page of an error may be longer than a receipt, and its code must still be read. */
    private const int MAX_RESPONSE_BYTES = 1024 * 1024;

    public function __construct(private readonly ConnectorHttpTransport $transport) {}

    public function send(ConnectorAccount $account, ClassificationDelivery $delivery): ConnectorHttpResult
    {
        $settings = (array) $account->settings;
        $method = $delivery->isTree() ? ClassificationProtocol::TREE : ClassificationProtocol::ASSIGNMENT;
        $headers = [
            'Authorization' => 'bearer '.(((array) $account->credentials)['api_key'] ?? ''),
            'Content-Type' => 'application/json; charset=utf-8',
            'User-Agent' => 'babypark-b2b/'.config('app.version', 'dev'),
            ...(filled($settings['odoo_db'] ?? null) ? ['X-Odoo-Database' => (string) $settings['odoo_db']] : []),
        ];

        return $this->transport->send(new ConnectorOutboundRequest(
            new Request('POST', sprintf('%s/json/2/%s/%s', rtrim((string) $account->base_url, '/'), ClassificationProtocol::MODEL, $method), $headers, (string) $delivery->body),
            new ConnectorTransportLimits(connectTimeoutSeconds: 5.0, totalTimeoutSeconds: 30.0, maxResponseBodyBytes: self::MAX_RESPONSE_BYTES),
        ));
    }
}
