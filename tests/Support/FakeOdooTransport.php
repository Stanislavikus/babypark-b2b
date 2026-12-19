<?php

namespace Tests\Support;

use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\TransportFailureReason;
use Psr\Http\Message\RequestInterface;

final class FakeOdooTransport implements ConnectorHttpTransport
{
    /** @var list<array{request: RequestInterface, body: string}> */
    public array $recorded = [];

    /** @var list<array{status: int, body: string, headers?: array<string, list<string>>}> */
    private array $responses = [];

    public function pushResponse(int $status, string $body, array $headers = []): void
    {
        $this->responses[] = [
            'status' => $status,
            'body' => $body,
            'headers' => $headers,
        ];
    }

    public function pushJson(int $status, mixed $payload, array $headers = []): void
    {
        $this->pushResponse($status, json_encode($payload, JSON_THROW_ON_ERROR), $headers);
    }

    public function send(#[\SensitiveParameter] ConnectorOutboundRequest $request): ConnectorHttpResult
    {
        $body = (string) $request->request->getBody();
        $this->recorded[] = [
            'request' => $request->request,
            'body' => $body,
        ];

        if ($this->responses === []) {
            throw new ConnectorTransportException(TransportFailureReason::ConnectionFailed);
        }

        $next = array_shift($this->responses);

        return new ConnectorHttpResult(
            statusCode: $next['status'],
            headers: $next['headers'] ?? [],
            body: $next['body'],
        );
    }

    /**
     * @return list<string>
     */
    public function allRequestBodies(): array
    {
        return array_map(fn (array $row): string => $row['body'], $this->recorded);
    }
}
