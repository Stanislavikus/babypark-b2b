<?php

namespace App\Services\Ai\Texts;

use App\Enums\ContentRule;
use App\Enums\SyncDataDomain;
use App\Enums\SyncSemanticOperation;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductContentSetting;
use App\Models\SyncConfiguration;
use App\Models\Workspace;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Sync\ProductChannelSelectionService;

/**
 * Answers what to prepare for a product, whichever process does it. Every rule is inherited on its own and the level nearest to the product wins:
 * product, brand, category (its parents after it), channel, shop, platform (ADR-049).
 */
final class TextRules
{
    public function __construct(private readonly ProductChannelSelectionService $channels) {}

    /** @return array<string, mixed> settings of the shop in force */
    public function settings(Workspace $workspace): array
    {
        return ProcessVersions::of(TextSettings::class)->settings($workspace);
    }

    /**
     * @param  iterable<Product>  $products
     * @param  ?string  $channelId  the rules of a channel count only for texts written for it
     * @return array<int, array<string, TextRule>> by product, by rule
     */
    public function for(Workspace $workspace, iterable $products, ?string $channelId = null): array
    {
        $products = collect($products);
        $settings = $this->settings($workspace);
        $platform = ProcessVersions::of(TextSettings::class)->base($workspace)['rules'];
        $own = ProductContentSetting::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->whereIntegerInRaw('product_id', $products->pluck('id')->all())->pluck('rules', 'product_id');
        $parents = collect($settings['sets'])->pluck('categories')->flatten()->isEmpty() ? []
            : Category::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->pluck('parent_id', 'id')->all();
        $result = [];

        foreach ($products as $product) {
            $levels = [
                ['product', null, (array) ($own[$product->id] ?? [])],
                ...$this->sets('brand', $settings['sets'], 'brands', array_filter([(string) $product->brand_id])),
                ...$this->sets('category', $settings['sets'], 'categories', $this->withParents($product->category_id, $parents)),
                ...$this->sets('channel', $settings['sets'], 'channels', array_filter([$channelId])),
            ];
            foreach (ContentRule::switchableValues() as $rule) {
                $isOn = in_array($rule, $settings['rules'], true);
                $result[$product->id][$rule] = new TextRule($isOn, $isOn === in_array($rule, $platform, true) ? 'platform' : 'shop');
                foreach ($levels as [$level, $set, $rules]) {
                    if (isset($rules[$rule]) && ! ($level === 'channel' && ContentRule::from($rule)->isSharedByChannels())) {
                        $result[$product->id][$rule] = new TextRule($rules[$rule] === TextSettings::ON, $level, $set);
                        break;
                    }
                }
            }
        }

        return $result;
    }

    /** @return array<string, string> connector account => name of the channel */
    public function channels(Workspace $workspace): array
    {
        return SyncConfiguration::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('data_domain', SyncDataDomain::Products)
            ->with('connectorAccount.connectorDefinition')->orderBy('connector_account_id')->get()
            ->filter(static fn (SyncConfiguration $configuration): bool => $configuration->connectorAccount !== null
                && $configuration->enabledOperationSet()->contains(SyncSemanticOperation::Export))
            ->mapWithKeys(fn (SyncConfiguration $configuration): array => [(string) $configuration->connector_account_id => $this->channels->channelLabel($configuration)])
            ->all();
    }

    /** @return array<string, string> channels that get texts of their own */
    public function channelsWithOwnTexts(Workspace $workspace): array
    {
        $own = array_column(array_filter($this->settings($workspace)['channels'], static fn (array $channel): bool => $channel['own_texts']), 'id');

        return array_intersect_key($this->channels($workspace), array_flip($own));
    }

    /**
     * Rules of the sets given to one of the owners, the nearest owner first.
     *
     * @param  list<array<string, mixed>>  $sets
     * @param  array<string>  $owners
     * @return list<array{0: string, 1: string, 2: array<string, string>}>
     */
    private function sets(string $level, array $sets, string $target, array $owners): array
    {
        $found = [];
        foreach ($owners as $owner) {
            foreach ($sets as $set) {
                if (in_array($owner, $set[$target], true)) {
                    $found[] = [$level, TextSettings::setName($set), $set['rules']];
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<int, ?int>  $parents
     * @return list<string>
     */
    private function withParents(?int $categoryId, array $parents): array
    {
        $path = [];
        while ($categoryId !== null && ! in_array((string) $categoryId, $path, true)) {
            $path[] = (string) $categoryId;
            $categoryId = $parents[$categoryId] ?? null;
        }

        return $path;
    }
}
