<?php

namespace App\Services\Catalog\Brands;

use App\Models\Brand;
use App\Models\BrandSource;
use DateTimeInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A brand as it was before a decision, kept for a short time so that a slip can be taken back. */
final readonly class BrandDecisionMemory
{
    private const array BRAND = ['country_code', 'website_url', 'logo_media_asset_id'];

    private const array LOOKUP = ['state', 'refused'];

    private const array SOURCE = ['state', 'reason', 'takes_facts', 'for_buyers', 'for_all_categories', 'decided_by_user_id', 'decided_at'];

    /** @param array{workspace: string, brand: string, fields: array<string, mixed>, lookup: array<string, mixed>, sources: array<string, array<string, mixed>>} $data */
    private function __construct(private array $data) {}

    public static function take(Brand $brand): self
    {
        return new self([
            'workspace' => (string) $brand->workspace_id, 'brand' => (string) $brand->id,
            'fields' => $brand->only(self::BRAND),
            'lookup' => Arr::only(BrandProposals::of($brand)?->getAttributes() ?? [], self::LOOKUP),
            'sources' => self::sources($brand),
        ]);
    }

    public function keep(string $actorId, DateTimeInterface $until): string
    {
        $key = (string) Str::uuid();
        $brand = Brand::withoutWorkspaceScope()->findOrFail($this->data['brand']);
        Cache::put(self::name($key), [...$this->data, 'actor' => $actorId, 'after' => self::fingerprint($brand)], $until);

        return $key;
    }

    public static function restore(string $key, string $actorId, string $workspaceId): bool
    {
        $data = Cache::pull(self::name($key));
        if (! is_array($data) || $data['actor'] !== $actorId || $data['workspace'] !== $workspaceId) {
            return false;
        }

        return DB::transaction(static function () use ($data): bool {
            $brand = Brand::withoutWorkspaceScope()->where('workspace_id', $data['workspace'])->whereKey($data['brand'])->lockForUpdate()->first();
            // Somebody has worked on the brand since: their work is worth more than the way back.
            if ($brand === null || self::fingerprint($brand) !== $data['after']) {
                return false;
            }
            $brand->update($data['fields']);
            BrandProposals::of($brand)?->setRawAttributes([...BrandProposals::of($brand)->getAttributes(), ...$data['lookup']])->save();
            foreach (BrandSource::withoutWorkspaceScope()->where('brand_id', $brand->id)->get() as $source) {
                $was = $data['sources'][$source->id] ?? null;
                if ($was === null) {
                    $source->delete();

                    continue;
                }
                $source->setRawAttributes([...$source->getAttributes(), ...Arr::except($was, 'categories')])->save();
                $source->categories()->syncWithPivotValues($was['categories'], ['workspace_id' => $brand->workspace_id]);
                $source->touch();
            }

            return true;
        });
    }

    /** @return array<string, array<string, mixed>> */
    private static function sources(Brand $brand): array
    {
        return BrandSource::withoutWorkspaceScope()->where('brand_id', $brand->id)->with(['categories' => static fn ($query) => $query->withoutGlobalScopes()])->get()
            ->mapWithKeys(static fn (BrandSource $source): array => [$source->id => [
                ...Arr::only($source->getAttributes(), self::SOURCE), 'categories' => $source->categories->modelKeys(),
            ]])->all();
    }

    private static function fingerprint(Brand $brand): string
    {
        return md5(serialize([$brand->only(self::BRAND), collect(self::sources($brand))->sortKeys()->all()]));
    }

    private static function name(string $key): string
    {
        return 'brand-decision:'.$key;
    }
}
