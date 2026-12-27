<?php

namespace App\Services\Catalog\Brands;

use App\Enums\BrandSourceReason;
use App\Enums\BrandSourceState;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The only writer of the addresses of a brand, and the only answer to «is this page from the manufacturer». */
final class BrandSourceRegistry
{
    public function __construct(private readonly WorkspaceAuthorization $authorization, private readonly BrandProposals $proposals) {}

    /** True only for an address that was confirmed. A name inside an address is never enough. */
    public function confirms(string $workspaceId, ?string $brandId, string $url): bool
    {
        $page = BrandAddress::parse($url);
        if ($brandId === null || $page === null) {
            return false;
        }
        $sources = BrandSource::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('brand_id', $brandId)->get(['host', 'path', 'state']);
        $covering = $sources->filter(static fn (BrandSource $source): bool => self::address($source)?->covers($page) ?? false);

        // The most exact address decides: a refused section of a confirmed site stays refused.
        return $covering->sortByDesc(static fn (BrandSource $source): int => substr_count($source->host, '.') * 1000 + strlen($source->path))
            ->first()?->state === BrandSourceState::Confirmed;
    }

    /** @return list<string> confirmed addresses without the scheme, to search on them */
    public function sites(string $workspaceId, ?string $brandId): array
    {
        return $brandId === null ? [] : BrandSource::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('brand_id', $brandId)
            ->where('state', BrandSourceState::Confirmed)->orderByRaw("case reason when 'official_site' then 0 when 'person' then 1 else 2 end")->orderBy('host')->orderBy('path')
            ->get(['host', 'path'])->map(static fn (BrandSource $source): string => $source->host.$source->path)->all();
    }

    /** An address typed by a person is confirmed by that. */
    public function add(User $actor, Workspace $workspace, Brand $brand, string $url): BrandSource
    {
        $address = BrandAddress::parse($url) ?? throw ValidationException::withMessages(['url' => __('brand_card.errors.address')]);

        return DB::transaction(function () use ($actor, $workspace, $brand, $address): BrandSource {
            $this->authorize($actor, $workspace);
            $source = $this->put($brand, $address, BrandSourceState::Confirmed, BrandSourceReason::Person);
            $this->mark($source, BrandSourceState::Confirmed, $actor);

            return $source;
        });
    }

    public function decide(User $actor, Workspace $workspace, BrandSource $source, BrandSourceState $state): void
    {
        DB::transaction(function () use ($actor, $workspace, $source, $state): void {
            $this->authorize($actor, $workspace);
            $locked = BrandSource::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($source->id)->lockForUpdate()->firstOrFail();
            $this->mark($locked, $state, $actor);
        });
        $this->proposals->refresh($source->brand);
    }

    /**
     * Called inside the transaction that writes the site into the brand. A person chose or accepted the site, so its pages
     * are official, together with regional sites it links to that are named exactly like the brand. A refusal stays.
     */
    public function confirmOfficialSite(Brand $brand, User $actor): void
    {
        $address = BrandAddress::parse($brand->website_url);
        if ($address === null) {
            return;
        }
        $this->confirmProposed($this->put($brand, $address, BrandSourceState::Proposed, BrandSourceReason::OfficialSite), $actor);
        $name = new BrandNameMatch($brand->name);
        foreach ($this->of($brand)->where('linked_from', $address->host) as $source) {
            if ($name->isDomain($source->host)) {
                $this->confirmProposed($source, $actor);
            }
        }
    }

    /** @param list<array{address: BrandAddress, language: ?string}> $linked */
    public function propose(Brand $brand, BrandAddress $site, ?string $language, array $linked): void
    {
        $official = $this->put($brand, $site, BrandSourceState::Proposed, BrandSourceReason::OfficialSite, $language);
        if ($official->language === null && $language !== null) {
            $official->update(['language' => $language]);
        }
        $name = new BrandNameMatch($brand->name);
        foreach ($linked as ['address' => $address, 'language' => $linkLanguage]) {
            // The site was confirmed earlier, so the rule of confirmOfficialSite() is applied at once.
            $state = $official->state === BrandSourceState::Confirmed && $name->isDomain($address->host) ? BrandSourceState::Confirmed : BrandSourceState::Proposed;
            $this->put($brand, $address, $state, BrandSourceReason::LinkedFromOfficialSite, $linkLanguage, $site->host);
        }
    }

    /** The site turned out to be of somebody else: neither it nor what it links to is proposed any more. */
    public function refuseSite(Brand $brand, string $url, User $actor): void
    {
        $address = BrandAddress::parse($url);
        foreach ($address === null ? [] : $this->of($brand)->where('state', BrandSourceState::Proposed) as $source) {
            if ($source->host === $address->host || $source->linked_from === $address->host) {
                $this->mark($source, BrandSourceState::Rejected, $actor);
            }
        }
    }

    /** @return Collection<int, BrandSource> */
    private function of(Brand $brand): Collection
    {
        return BrandSource::withoutWorkspaceScope()->where('workspace_id', $brand->workspace_id)->where('brand_id', $brand->id)->get();
    }

    private function put(Brand $brand, BrandAddress $address, BrandSourceState $state, BrandSourceReason $reason, ?string $language = null, ?string $linkedFrom = null): BrandSource
    {
        return BrandSource::withoutWorkspaceScope()->createOrFirst(
            ['brand_id' => $brand->id, 'host' => $address->host, 'path' => $address->path],
            ['workspace_id' => $brand->workspace_id, 'language' => $language, 'state' => $state, 'reason' => $reason, 'linked_from' => $linkedFrom],
        );
    }

    private function confirmProposed(BrandSource $source, User $actor): void
    {
        if ($source->state === BrandSourceState::Proposed) {
            $this->mark($source, BrandSourceState::Confirmed, $actor);
        }
    }

    private function mark(BrandSource $source, BrandSourceState $state, User $actor): void
    {
        $source->update(['state' => $state, 'decided_by_user_id' => $actor->id, 'decided_at' => now()]);
    }

    private function authorize(User $actor, Workspace $workspace): void
    {
        $locked = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
        if (! $this->authorization->allows($actor, $locked, WorkspacePermissions::MANAGE_PRODUCTS)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    private static function address(BrandSource $source): ?BrandAddress
    {
        return BrandAddress::parse($source->host.$source->path);
    }
}
