<?php

namespace App\Services\Catalog\Brands;

use App\Enums\BrandLookupState;
use App\Enums\BrandSourceReason;
use App\Enums\BrandSourceState;
use App\Models\Brand;
use App\Models\BrandLookup;
use App\Models\BrandSource;
use Illuminate\Support\Collection;

/** What of the found data is still open. A filled field and a refused value are not. */
final class BrandProposals
{
    public static function of(Brand $brand): ?BrandLookup
    {
        return BrandLookup::withoutWorkspaceScope()->where('workspace_id', $brand->workspace_id)->where('brand_id', $brand->id)->first();
    }

    /** @return array{country_code?: string, website_url?: string} */
    public static function values(Brand $brand, ?BrandLookup $lookup): array
    {
        if ($lookup === null || $lookup->state->isWorking()) {
            return [];
        }

        return array_filter(
            ['country_code' => $lookup->country_code, 'website_url' => $lookup->website_url],
            static fn (?string $value, string $field): bool => filled($value) && blank($brand->{$field}) && ! $lookup->hasRefused($field, $value)
                && ($field !== 'website_url' || ! self::isRejectedSource($brand, $value)),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /** The same address was refused in the table of official addresses. */
    private static function isRejectedSource(Brand $brand, string $url): bool
    {
        $address = BrandAddress::parse($url);

        return $address !== null && BrandSource::withoutWorkspaceScope()->where('workspace_id', $brand->workspace_id)->where('brand_id', $brand->id)
            ->where('host', $address->host)->where('path', $address->path)->where('state', BrandSourceState::Rejected)->exists();
    }

    /** @return list<array{id: string, url: ?string, svg: ?string, preview: string, format: string, width: int, height: int, host: string}> */
    public static function logos(Brand $brand, ?BrandLookup $lookup): array
    {
        if ($lookup === null || $lookup->state->isWorking() || $brand->logo_media_asset_id !== null) {
            return [];
        }

        return array_values(array_filter($lookup->logos ?? [], static fn (array $logo): bool => ! $lookup->hasRefused('logo', $logo['id'])));
    }

    /** @return Collection<int, BrandSource> possible sites of the brand itself, the ones that fit its products first */
    public static function commonSites(Brand $brand): Collection
    {
        if ($brand->website_url !== null) {
            return new Collection;
        }
        // The found site may already be confirmed in the table as a source. It is still not the site of the brand.
        $found = BrandAddress::parse(self::values($brand, self::of($brand))['website_url'] ?? null)?->text();

        return self::sites($brand)
            ->filter(static fn (BrandSource $source): bool => $source->state === BrandSourceState::Proposed
                || ($source->state === BrandSourceState::Confirmed && $found !== null && $source->address()?->text() === $found))
            ->filter(static fn (BrandSource $source): bool => $source->for_all_categories && $source->reason !== BrandSourceReason::LinkedFromOfficialSite)
            ->sortBy(static fn (BrandSource $source): int => match ($source->fits) {
                true => 0, null => 1, false => 2
            })->values();
    }

    /** @return Collection<int, BrandSource> sites for some of its categories */
    public static function categorySites(Brand $brand): Collection
    {
        return self::open($brand)->filter(static fn (BrandSource $source): bool => ! $source->for_all_categories)->values();
    }

    /** @return Collection<int, BrandSource> sites of other countries that carry exactly the name of the brand; the rest waits in the table of the card */
    public static function regionalSites(Brand $brand): Collection
    {
        $name = new BrandNameMatch($brand->name);

        return self::open($brand)->filter(static fn (BrandSource $source): bool => $source->reason === BrandSourceReason::LinkedFromOfficialSite && $name->isDomain($source->host))->values();
    }

    /** @return Collection<int, BrandSource> */
    private static function open(Brand $brand): Collection
    {
        return self::sites($brand)->where('state', BrandSourceState::Proposed);
    }

    /** @return Collection<int, BrandSource> */
    private static function sites(Brand $brand): Collection
    {
        return BrandSource::withoutWorkspaceScope()->where('workspace_id', $brand->workspace_id)->where('brand_id', $brand->id)
            ->with(['categories' => static fn ($query) => $query->withoutGlobalScopes()])->orderBy('host')->orderBy('path')->get();
    }

    /** Keeps the state in step with the brand, so that lists can be filtered by it. */
    public function refresh(Brand $brand): void
    {
        $lookup = self::of($brand);
        if ($lookup === null || $lookup->state->isWorking() || $lookup->state === BrandLookupState::Failed) {
            return;
        }
        $hasValues = self::values($brand, $lookup) !== [];
        // Regional sites do not hold a brand in the queue: they only add sources to a site that is already there.
        $hasChoice = self::commonSites($brand)->isNotEmpty() || self::categorySites($brand)->isNotEmpty();
        $isClear = $lookup->is_certain && self::categorySites($brand)->isEmpty();

        $lookup->update(['state' => match (true) {
            $hasValues && $isClear => BrandLookupState::Certain,
            $hasValues, $hasChoice => BrandLookupState::Doubtful,
            self::logos($brand, $lookup) !== [] => BrandLookupState::ChooseLogo,
            $lookup->country_code === null && $lookup->website_url === null && ($lookup->logos ?? []) === [] => BrandLookupState::NotFound,
            default => BrandLookupState::Settled,
        }]);
    }
}
