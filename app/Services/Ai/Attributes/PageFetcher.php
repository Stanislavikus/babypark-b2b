<?php

namespace App\Services\Ai\Attributes;

use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Connectors\Transport\ConnectorTransportException;
use App\Support\Connectors\Transport\ConnectorTransportLimits;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;

/**
 * Opens a public page once, through the same guarded transport as every other foreign address (no private networks). A page
 * that refuses, or answers with a check against robots, stays unread: nothing here tries to get around it.
 */
final class PageFetcher
{
    private const int MAX_REDIRECTS = 4;

    private const int MAX_BYTES = 6_000_000;

    /** Shorter than this a page says nothing: usually a check against robots. */
    private const int MIN_LETTERS = 300;

    private const string USER_AGENT = 'Mozilla/5.0 (compatible; ProductDataReader/1.0)';

    public function __construct(
        private readonly ConnectorHttpTransport $transport,
        private readonly PageReader $reader,
        private readonly PdfPageReader $pdf,
    ) {}

    public function open(string $url): ?WebPage
    {
        try {
            $address = (new Uri($url))->withFragment('');
            for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
                $response = $this->transport->send(new ConnectorOutboundRequest(
                    new Request('GET', $address, ['Accept' => 'text/html,application/xhtml+xml,application/pdf', 'Accept-Language' => '*', 'User-Agent' => self::USER_AGENT]),
                    new ConnectorTransportLimits(5.0, 20.0, self::MAX_BYTES),
                ));
                $headers = array_change_key_case($response->headers);
                if (in_array($response->statusCode, [301, 302, 303, 307, 308], true) && filled($headers['location'][0] ?? null)) {
                    $address = UriResolver::resolve($address, new Uri($headers['location'][0]))->withFragment('');

                    continue;
                }
                $type = (string) ($headers['content-type'][0] ?? 'text/html');
                $page = match (true) {
                    $response->statusCode !== 200 => null,
                    str_starts_with($response->body, '%PDF') => $this->pdf->read($response->body),
                    str_contains($type, 'html') => $this->reader->read($response->body, preg_match('/charset=["\']?([\w-]+)/i', $type, $found) === 1 ? $found[1] : null),
                    default => null,
                };

                return $page !== null && mb_strlen($page->text) > self::MIN_LETTERS ? $page : null;
            }
        } catch (ConnectorTransportException|InvalidArgumentException) {
            // One page that does not open is not a failure of the search.
        }

        return null;
    }
}
