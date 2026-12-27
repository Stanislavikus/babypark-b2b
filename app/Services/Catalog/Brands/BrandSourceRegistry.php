<?php

namespace App\Services\Catalog\Brands;

use App\Enums\BrandSourceReason;
use App\Enums\BrandSourceState;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\Category;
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

    /** True only for a page of an address that was confirmed as a source of characteristics for this category. */
    public function confirms(string $workspaceId, ?string $brandId, string $url, ?int $categoryId = null): bool
    {
        $page = BrandAddress::parse($url);

        return $brandId !== null && $page !== null && BrandSiteRules::load($workspaceId, [$brandId])->isFactPage($brandId, $categoryId, $page);
    }

    /** @return list<string> addresses without the scheme, to search on them for characteristics of a product of this category */
    public function sites(string $workspaceId, ?string $brandId, ?int $categoryId = null): array
    {
        return $brandId === null ? [] : array_map(
            static fn (BrandSource $source): string => $source->host.$source->path,
            BrandSiteRules::load($workspaceId, [$brandId])->facts($brandId, $categoryId),
        );
    }

    /**
     * An address given by a person is confirmed by that.
     *
     * @param  list<int>|null  $categoryIds  null: for all categories
     */
    public function add(User $actor, Workspace $workspace, Brand $brand, string $url, ?array $categoryIds = null, bool $takesFacts = true, bool $forBuyers = false): BrandSource
    {
        $address = BrandAddress::parse($url) ?? throw ValidationException::withMessages(['url' => __('brand_card.errors.address')]);

        return DB::transaction(function () use ($actor, $workspace, $brand, $address, $url, $categoryIds, $takesFacts, $forBuyers): BrandSource {
            $this->authorize($actor, $workspace);
            $source = $this->put($brand, $address, BrandSourceReason::Person, ['url' => self::link($url)]);
            $this->write($source, $actor, $categoryIds, $takesFacts, $forBuyers);

            return $source;
        });
    }

    /** @param list<int>|null $categoryIds null: for all categories */
    public function change(User $actor, Workspace $workspace, BrandSource $source, ?array $categoryIds, bool $takesFacts, bool $forBuyers): void
    {
        DB::transaction(function () use ($actor, $workspace, $source, $categoryIds, $takesFacts, $forBuyers): void {
            $this->write($this->locked($actor, $workspace, $source), $actor, $categoryIds, $takesFacts, $forBuyers);
        });
        $this->proposals->refresh($source->brand);
    }

    public function decide(User $actor, Workspace $workspace, BrandSource $source, BrandSourceState $state): void
    {
        DB::transaction(function () use ($actor, $workspace, $source, $state): void {
            $locked = $this->locked($actor, $workspace, $source);
            if ($state === BrandSourceState::Confirmed) {
                $this->write($locked, $actor, $locked->for_all_categories ? null : $locked->categories->modelKeys(), true, ! $locked->for_all_categories);
            } else {
                $locked->update(['state' => $state, 'takes_facts' => false, 'for_buyers' => false, 'decided_by_user_id' => $actor->id, 'decided_at' => now()]);
            }
        });
        $this->proposals->refresh($source->brand);
    }

    /**
     * Called inside the transaction that writes the site into the brand. Showing the site to buyers and taking characteristics
     * from it are two decisions, and only the second one makes its pages a source.
     */
    public function siteChanged(Brand $brand, User $actor, bool $takesFacts, ?string $previousUrl = null): void
    {
        $address = BrandAddress::parse($brand->website_url);
        $previous = BrandAddress::parse($previousUrl);
        if ($previous !== null && $previous->text() !== $address?->text()) {
            // The site was replaced, so it was not the right one any more.
            $this->of($brand)->where('host', $previous->host)->where('path', $previous->path)->where('reason', BrandSourceReason::OfficialSite)
                ->each(static fn (BrandSource $source) => $source->update(['takes_facts' => false]));
        }
        if ($address === null) {
            return;
        }
        $source = $this->put($brand, $address, BrandSourceReason::OfficialSite, ['url' => $brand->website_url]);
        if ($takesFacts || $source->state !== BrandSourceState::Rejected) {
            $source->update(['reason' => BrandSourceReason::OfficialSite]);
            $this->write($source, $actor, null, $takesFacts, false);
        }
    }

    /** @param list<array{address: BrandAddress, language: ?string}> $linked */
    public function propose(Brand $brand, BrandAddress $site, string $url, ?string $language, array $linked, ?BrandSiteCheck $check = null): void
    {
        $official = $this->put($brand, $site, BrandSourceReason::OfficialSite, ['url' => $url, 'language' => $language, 'fits' => $check?->fits, 'note' => $check?->note]);
        if ($official->language === null && $language !== null) {
            $official->update(['language' => $language]);
        }
        foreach ($linked as ['address' => $address, 'language' => $linkLanguage]) {
            $this->put($brand, $address, BrandSourceReason::LinkedFromOfficialSite, ['language' => $linkLanguage, 'linked_from' => $site->host]);
        }
    }

    /**
     * Another possible site of the brand, or the site of some of its categories.
     *
     * @param  list<int>|null  $categoryIds
     */
    public function proposeNamed(Brand $brand, BrandAddress $site, string $url, ?string $language, BrandSiteCheck $check, ?array $categoryIds = null): void
    {
        $source = $this->put($brand, $site, BrandSourceReason::Named, ['url' => $url, 'language' => $language, 'fits' => $check->fits, 'note' => $check->note,
            'for_all_categories' => $categoryIds === null]);
        if ($source->state === BrandSourceState::Proposed && $categoryIds !== null) {
            $source->update(['reason' => BrandSourceReason::Named, 'for_all_categories' => false]);
            $source->categories()->syncWithPivotValues($categoryIds, ['workspace_id' => $brand->workspace_id]);
        }
    }

    /** Called inside a transaction of the choice, already authorized. */
    public function choose(User $actor, Brand $brand, BrandChoice $choice): void
    {
        foreach ($this->of($brand)->where('state', BrandSourceState::Proposed) as $source) {
            $isRegional = $source->reason === BrandSourceReason::LinkedFromOfficialSite;
            if (isset($choice->categorySites[$source->id])) {
                $this->write($source, $actor, $choice->categorySites[$source->id], $choice->takesFacts, true);
            } elseif (in_array($source->id, $choice->regionalSites, true)) {
                $this->write($source, $actor, null, $choice->takesFacts, false);
            } elseif ($choice->refusesRest && ! $isRegional && $source->id !== $choice->commonSiteId
                && ($source->for_all_categories ? $choice->commonSiteId !== null : $choice->commonSiteId !== null || $choice->categorySites !== [])) {
                $this->refuse($source, $actor);
            }
        }
    }

    /** The site turned out to be of somebody else: neither it nor what it links to is proposed any more. */
    public function refuseSite(Brand $brand, string $url, User $actor): void
    {
        $address = BrandAddress::parse($url);
        foreach ($address === null ? [] : $this->of($brand)->where('state', BrandSourceState::Proposed) as $source) {
            if ($source->host === $address->host || $source->linked_from === $address->host) {
                $this->refuse($source, $actor);
            }
        }
    }

    /** @return Collection<int, BrandSource> */
    private function of(Brand $brand): Collection
    {
        return BrandSource::withoutWorkspaceScope()->where('workspace_id', $brand->workspace_id)->where('brand_id', $brand->id)
            ->with(['categories' => static fn ($query) => $query->withoutGlobalScopes()])->get();
    }

    /** @param array<string, mixed> $data */
    private function put(Brand $brand, BrandAddress $address, BrandSourceReason $reason, array $data = []): BrandSource
    {
        $source = BrandSource::withoutWorkspaceScope()->createOrFirst(
            ['brand_id' => $brand->id, 'host' => $address->host, 'path' => $address->path],
            ['workspace_id' => $brand->workspace_id, 'state' => BrandSourceState::Proposed, 'reason' => $reason, 'for_all_categories' => true, ...$data],
        );
        // A new search may know more about an address that nobody has decided yet.
        if (! $source->wasRecentlyCreated && $source->state === BrandSourceState::Proposed) {
            $source->update(array_filter(['url' => $data['url'] ?? null, 'fits' => $data['fits'] ?? null, 'note' => $data['note'] ?? null], static fn (mixed $value): bool => $value !== null));
        }

        return $source;
    }

    /** @param list<int>|null $categoryIds null: for all categories, where buyers see the site of the brand itself */
    private function write(BrandSource $source, User $actor, ?array $categoryIds, bool $takesFacts, bool $forBuyers): void
    {
        if ($categoryIds !== null) {
            $categoryIds = Category::withoutWorkspaceScope()->where('workspace_id', $source->workspace_id)->whereKey($categoryIds)->pluck('id')->map(intval(...))->all();
            if ($categoryIds === []) {
                throw ValidationException::withMessages(['categories' => __('brand_card.errors.categories')]);
            }
        }
        $forBuyers = $forBuyers && $categoryIds !== null;
        if ($forBuyers) {
            // Two addresses for buyers of one category would leave the choice to chance.
            $other = BrandSource::withoutWorkspaceScope()->where('brand_id', $source->brand_id)->whereKeyNot($source->id)
                ->where('state', BrandSourceState::Confirmed)->where('for_buyers', true)
                ->whereHas('categories', static fn ($query) => $query->withoutGlobalScopes()->whereIn('categories.id', $categoryIds))->first();
            if ($other !== null) {
                throw ValidationException::withMessages(['categories' => __('brand_card.errors.two_sites', ['site' => $other->address()?->text() ?? $other->host])]);
            }
        }
        $source->update([
            'state' => BrandSourceState::Confirmed, 'for_all_categories' => $categoryIds === null, 'takes_facts' => $takesFacts, 'for_buyers' => $forBuyers,
            'decided_by_user_id' => $actor->id, 'decided_at' => now(),
        ]);
        $source->categories()->syncWithPivotValues($categoryIds ?? [], ['workspace_id' => $source->workspace_id]);
        // The check for changed products looks at the time of the row, and the list of categories lives beside it.
        $source->touch();
        $source->unsetRelation('categories');
    }

    private function refuse(BrandSource $source, User $actor): void
    {
        $source->update(['state' => BrandSourceState::Rejected, 'takes_facts' => false, 'for_buyers' => false, 'decided_by_user_id' => $actor->id, 'decided_at' => now()]);
    }

    private function locked(User $actor, Workspace $workspace, BrandSource $source): BrandSource
    {
        $this->authorize($actor, $workspace);

        return BrandSource::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($source->id)->lockForUpdate()->firstOrFail();
    }

    private function authorize(User $actor, Workspace $workspace): void
    {
        $locked = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
        if (! $this->authorization->allows($actor, $locked, WorkspacePermissions::MANAGE_PRODUCTS)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    private static function link(string $url): string
    {
        return mb_substr(preg_match('#^https?://#i', trim($url)) === 1 ? trim($url) : 'https://'.trim($url), 0, 512);
    }
}
