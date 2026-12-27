<?php

namespace App\Services\Catalog\Brands;

use App\Enums\BrandLookupState;
use App\Enums\BrandSourceState;
use App\Models\Brand;
use App\Models\BrandLookup;
use App\Models\BrandSource;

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

    /** Keeps the state in step with the brand, so that lists can be filtered by it. */
    public function refresh(Brand $brand): void
    {
        $lookup = self::of($brand);
        if ($lookup === null || $lookup->state->isWorking() || $lookup->state === BrandLookupState::Failed) {
            return;
        }
        $hasOpenSources = BrandSource::withoutWorkspaceScope()->where('workspace_id', $brand->workspace_id)
            ->where('brand_id', $brand->id)->where('state', BrandSourceState::Proposed)->exists();
        $hasValues = self::values($brand, $lookup) !== [];

        $lookup->update(['state' => match (true) {
            $hasValues && $lookup->is_certain => BrandLookupState::Certain,
            $hasValues, $hasOpenSources => BrandLookupState::Doubtful,
            self::logos($brand, $lookup) !== [] => BrandLookupState::ChooseLogo,
            $lookup->country_code === null && $lookup->website_url === null && ($lookup->logos ?? []) === [] => BrandLookupState::NotFound,
            default => BrandLookupState::Settled,
        }]);
    }
}
