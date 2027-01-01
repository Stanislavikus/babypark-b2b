<?php

namespace App\Services\Ai\Attributes;

use App\Enums\AiFailure;
use App\Models\AiConnection;
use App\Models\Workspace;
use App\Services\Ai\AiCall;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiGateway;
use App\Services\Ai\DataCall;
use App\Services\Ai\DataEndpoint;
use Illuminate\Support\Facades\Cache;

/**
 * The only way of the research to the outside. The same question about the same evidence is asked and paid once: a repeated
 * run costs nothing and cannot change a value while its pages and the rules are the same. Kept per shop.
 */
final class ResearchMemory
{
    private const int DAYS = 30;

    /** A page that did not open may open tomorrow. */
    private const int CLOSED_HOURS = 24;

    private string $spent = '0';

    public function __construct(
        private readonly AiGateway $gateway,
        private readonly PageFetcher $pages,
    ) {}

    /** What was really paid since the object was made. */
    public function spentUsd(): string
    {
        return $this->spent;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws AiCallFailed
     */
    public function ask(AiCall $call): array
    {
        return Cache::remember($this->key($call->workspaceId, 'answer', $call->requestHash()), now()->addDays(self::DAYS), function () use ($call): array {
            $result = $this->gateway->run($call);
            $this->spent = bcadd($this->spent, $result->costUsd, 6);

            return $result->data;
        });
    }

    /**
     * @return list<array{url: string, title: string, text: string}>
     *
     * @throws AiCallFailed
     */
    public function search(Workspace $workspace, string $query, string $country, string $language): array
    {
        return Cache::remember($this->key((string) $workspace->id, 'search', $country.$language.$query), now()->addDays(self::DAYS), function () use ($workspace, $query, $country, $language): array {
            $connection = self::searchConnection($workspace) ?? throw new AiCallFailed(AiFailure::WebToolsUnsupported);
            $cost = DataEndpoint::WebSearch->cost(1);
            $answer = $this->gateway->data(new DataCall($connection, (string) $workspace->id, AttributeResearch::TASK, DataEndpoint::WebSearch, [
                'q' => $query, 'gl' => strtolower($country), 'hl' => $language, 'num' => 10,
            ], $cost));
            $this->spent = bcadd($this->spent, $cost, 6);

            $found = [];
            foreach ((array) ($answer['organic'] ?? []) as $item) {
                if (! is_array($item) || preg_match('#^https?://#i', (string) ($item['link'] ?? '')) !== 1 || self::isWrapped((string) $item['link'])) {
                    continue;
                }
                $facts = array_filter((array) ($item['attributes'] ?? []), is_scalar(...));
                $found[] = [
                    'url' => self::address((string) $item['link']),
                    'title' => (string) ($item['title'] ?? ''),
                    'text' => implode("\n", [(string) ($item['title'] ?? ''), (string) ($item['snippet'] ?? ''), ...array_map(static fn (string|int $name, mixed $value): string => "{$name}: {$value}", array_keys($facts), $facts)]),
                ];
            }

            return $found;
        });
    }

    public function page(Workspace $workspace, string $url): ?WebPage
    {
        $key = $this->key((string) $workspace->id, 'page', $url);
        $kept = Cache::get($key);
        if ($kept === null) {
            $page = $this->pages->open($url);
            $kept = $page === null ? ['closed' => true] : ['title' => $page->title, 'data' => $page->data, 'text' => $page->text];
            Cache::put($key, $kept, $page === null ? now()->addHours(self::CLOSED_HOURS) : now()->addDays(self::DAYS));
        }

        return isset($kept['closed']) ? null : new WebPage($kept['title'], $kept['data'], $kept['text']);
    }

    public static function searchConnection(Workspace $workspace): ?AiConnection
    {
        return AiConnection::usableBy((string) $workspace->id)->where('driver', DataEndpoint::WebSearch->driver())->where('is_enabled', true)->first();
    }

    /** An address of the search engine itself hides the page: all such results would count as one site. */
    private static function isWrapped(string $url): bool
    {
        return preg_match('#^https?://(?:www\.)?google\.[a-z.]+/(?:goto|url)\?#i', $url) === 1;
    }

    /** One page has one address: without the place on it and without the marks the search adds for its statistics. */
    private static function address(string $url): string
    {
        return rtrim((string) preg_replace('/(?<=[?&])(?:srsltid|utm_\w+|gclid)=[^&]*(?:&|$)/', '', explode('#', $url)[0]), '?&');
    }

    private function key(string $workspaceId, string $kind, string $what): string
    {
        return "attribute-research:{$workspaceId}:{$kind}:".hash('sha256', $what);
    }
}
