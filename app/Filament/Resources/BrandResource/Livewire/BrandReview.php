<?php

namespace App\Filament\Resources\BrandResource\Livewire;

use App\Enums\BrandLookupState;
use App\Filament\Resources\BrandResource;
use App\Models\Brand;
use App\Models\BrandSource;
use App\Models\User;
use App\Services\Catalog\Brands\BrandCategories;
use App\Services\Catalog\Brands\BrandChoice;
use App\Services\Catalog\Brands\BrandLookupService;
use App\Services\Catalog\Brands\BrandProposals;
use App\Support\Media\Exceptions\MediaIngestException;
use App\Support\Workspace\WorkspaceContext;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** Decisions about found data, brand after brand, beside the list. Only what is ticked here is written. */
final class BrandReview extends Component
{
    #[Locked]
    public ?string $brandId = null;

    /** A person has opened it; until then a narrow screen shows the list alone. */
    #[Locked]
    public bool $isOpened = false;

    public bool $country = true;

    public ?string $site = null;

    /** @var array<string, bool> address => taken */
    public array $categorySites = [];

    /** @var array<string, list<string>> address => categories */
    public array $categories = [];

    public bool $takesFacts = true;

    public bool $regional = false;

    public ?string $logo = null;

    public function mount(): void
    {
        $this->show($this->queue()[0] ?? null);
    }

    #[On('brand-review-open')]
    public function open(string $brandId): void
    {
        $this->isOpened = true;
        $this->show(in_array($brandId, $this->queue(), true) ? $brandId : null);
    }

    #[On('brand-review-refresh')]
    public function refreshQueue(): void
    {
        if ($this->brandId === null || ! in_array($this->brandId, $this->queue(), true)) {
            $this->show($this->queue()[0] ?? null);
        }
    }

    public function step(int $by): void
    {
        $queue = $this->queue();
        if ($queue !== []) {
            $at = array_search($this->brandId, $queue, true);
            $this->show($queue[(($at === false ? 0 : $at) + ($by < 0 ? -1 : 1) + count($queue)) % count($queue)]);
        }
    }

    public function close(): void
    {
        $this->isOpened = false;
        $this->show(null);
    }

    public function save(): void
    {
        $brand = $this->brand();
        if ($brand === null || ! BrandResource::canManageCurrentWorkspaceProducts()) {
            return;
        }
        $sites = array_intersect_key($this->categories, array_filter($this->categorySites));
        if (in_array([], $sites, true)) {
            $this->addError('save', __('brand_card.errors.categories'));

            return;
        }
        $choice = new BrandChoice(
            country: $this->country,
            commonSiteId: $this->site,
            categorySites: array_map(static fn (array $ids): array => array_map(intval(...), array_values($ids)), $sites),
            regionalSites: $this->regional && $this->site !== null ? BrandProposals::regionalSites($brand)->modelKeys() : [],
            takesFacts: $this->takesFacts,
            logoId: $this->logo,
            refusesRest: true,
        );
        $queue = $this->queue();
        $next = $queue[(int) array_search($brand->id, $queue, true) + 1] ?? $queue[0] ?? null;
        try {
            $key = app(BrandLookupService::class)->decide($this->actor(), app(WorkspaceContext::class)->current(), $brand, $choice);
        } catch (MediaIngestException $exception) {
            $this->addError('save', __('brand_card.logo_failed').'. '.$exception->getMessage());

            return;
        } catch (ValidationException $exception) {
            $this->addError('save', collect($exception->errors())->flatten()->first() ?? '');

            return;
        }
        $this->show($next === $brand->id ? null : $next);
        $this->dispatch('brand-reviewed', key: $key, name: $brand->name);
    }

    public function render(): View
    {
        $brand = $this->brand();
        $queue = $this->queue();
        if ($brand === null) {
            return view('filament.brand-review', ['brand' => null]);
        }
        $lookup = BrandProposals::of($brand);
        $values = BrandProposals::values($brand, $lookup);
        $common = BrandProposals::commonSites($brand);
        $own = BrandProposals::categorySites($brand);
        $regional = BrandProposals::regionalSites($brand);
        $taken = [...$common->where('id', $this->site)->all(), ...$own->filter(fn (BrandSource $source): bool => (bool) ($this->categorySites[$source->id] ?? false))->all()];

        return view('filament.brand-review', [
            'brand' => $brand, 'position' => (int) array_search($brand->id, $queue, true) + 1, 'total' => count($queue),
            'countryCode' => $values['country_code'] ?? null, 'isAgreed' => (bool) $lookup?->is_certain,
            'common' => $common, 'own' => $own, 'regionalSites' => $regional,
            'options' => $own->isEmpty() ? [] : BrandCategories::options($brand),
            'logos' => BrandProposals::logos($brand, $lookup),
            'saved' => array_values(array_filter([
                $this->country && isset($values['country_code']) ? __('brand_card.part.country') : null,
                $taken !== [] ? trans_choice('brand_card.part.sites', count($taken), ['count' => count($taken)]) : null,
                $this->logo !== null ? __('brand_card.part.logo') : null,
            ])),
            'refused' => array_values(array_filter([
                ! $this->country && isset($values['country_code']) ? __('brand_card.part.country') : null,
                ...($taken === [] ? [] : [...$common->where('id', '!=', $this->site)->filter(fn (): bool => $this->site !== null)->all(), ...$own->reject(static fn (BrandSource $source): bool => in_array($source, $taken, true))->all()]),
            ])),
            'facts' => $this->takesFacts ? [...$taken, ...($this->regional && $this->site !== null ? $regional->all() : [])] : [],
        ]);
    }

    private function show(?string $brandId): void
    {
        $this->resetErrorBag();
        $this->reset('country', 'site', 'categorySites', 'categories', 'takesFacts', 'regional', 'logo');
        $this->brandId = $brandId;
        $brand = $this->brand();
        if ($brand === null) {
            return;
        }
        // Ticked beforehand is only what the check of the site and the models agree on; a doubtful site is chosen by hand.
        $common = BrandProposals::commonSites($brand);
        $lookup = BrandProposals::of($brand);
        $first = $common->first();
        $this->site = $first !== null && ($lookup?->is_certain || ($common->count() === 1 && $first->fits === true)) ? $first->id : null;
        foreach (BrandProposals::categorySites($brand) as $source) {
            $this->categorySites[$source->id] = $source->fits === true;
            $this->categories[$source->id] = array_map(strval(...), $source->categories->modelKeys());
        }
    }

    /** @return list<string> brands with something to decide, those with more products first */
    private function queue(): array
    {
        return Brand::query()->whereHas('lookup', static fn ($query) => $query->whereIn('state', BrandLookupState::open()))
            ->withCount('products')->orderByDesc('products_count')->orderBy('name')->pluck('id')->map(strval(...))->all();
    }

    private function brand(): ?Brand
    {
        return $this->brandId === null ? null : Brand::query()->withCount('products')->find($this->brandId);
    }

    private function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
