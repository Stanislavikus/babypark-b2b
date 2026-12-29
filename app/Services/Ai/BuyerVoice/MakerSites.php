<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BrandSourceState;
use App\Models\BrandSource;
use App\Models\BuyerVoiceRecord;
use App\Models\Workspace;
use Illuminate\Support\Collection;

/** Reviews on the site of the maker: it decides which of them are shown, so they do not count as independent. */
final class MakerSites
{
    /**
     * @param  Collection<int, BuyerVoiceRecord>  $reviews
     * @return Collection<int, BuyerVoiceRecord> with the places they had
     */
    public function without(Workspace $workspace, string $modelKey, Collection $reviews): Collection
    {
        $brand = self::letters(explode('|', $modelKey)[0]);
        $hosts = BrandSource::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('state', BrandSourceState::Confirmed)
            ->with(['brand' => static fn ($query) => $query->withoutGlobalScopes()])->get()
            ->filter(static fn (BrandSource $source): bool => self::letters((string) $source->brand?->name) === $brand)
            ->pluck('host')->map(self::host(...))->all();

        return $reviews->reject(static fn (BuyerVoiceRecord $review): bool => self::isOf((string) $review->source_name, $brand, $hosts));
    }

    /** @param list<string> $hosts  confirmed addresses of the brand */
    private static function isOf(string $shop, string $brand, array $hosts): bool
    {
        $host = self::host($shop);
        if (array_any($hosts, static fn (string $own): bool => $host === $own || str_ends_with($host, '.'.$own))) {
            return true;
        }
        // «medivon.pl» and «shop.medivon.com»; a shop that only begins with the same letters is another one.
        $labels = explode('.', $host);

        return $brand !== '' && in_array($brand, array_map(self::letters(...), count($labels) > 1 ? array_slice($labels, 0, -1) : $labels), true);
    }

    private static function host(string $text): string
    {
        $text = preg_replace('#^[a-z]+://#', '', mb_strtolower(trim($text)));

        return preg_replace('/^www\./', '', explode('/', $text)[0]);
    }

    private static function letters(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\d]+/u', '', mb_strtolower($text));
    }
}
