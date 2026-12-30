<?php

namespace App\Services\Ai\Texts;

use App\Enums\ContentRule;
use App\Enums\TextProposalState;
use App\Models\Product;
use App\Models\ProductChannelText;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\ProductTextProposal;
use App\Models\ProductTextRun;
use App\Models\Workspace;
use App\Services\Localization\ChannelTexts;
use App\Services\Localization\ContentLocaleResolver;

/** Everything the card of a product shows about its texts: by channel, language and kind. */
final readonly class ProductTextReport
{
    /**
     * @param  list<string>  $languages
     * @param  array<string, string>  $channels  '' is the common text of all channels
     * @param  array<string, TextRule>  $rules
     * @param  array<string, array<string, array<string, array{text: ?string, origin: ?string, proposal: ?ProductTextProposal, isOutdated: bool, accepted: ?ProductTextProposal}>>>  $texts
     *                                                                                                                                                                                       by channel, language, field
     * @param  list<array{name: string, value: string}>  $facts
     */
    private function __construct(
        public array $languages,
        public array $channels,
        public array $rules,
        public array $texts,
        public array $facts,
        public bool $isWriting,
    ) {}

    public static function of(Workspace $workspace, Product $product): self
    {
        $rules = app(TextRules::class);
        $writer = app(ProductTextWriter::class);
        $own = app(ChannelTexts::class)->of((string) $workspace->id, (int) $product->id);
        $names = $rules->channels($workspace);
        $shown = array_intersect_key($names, $rules->channelsWithOwnTexts($workspace) + array_flip($own->pluck('connector_account_id')->all()));
        $channels = ['' => __('ai.texts.launch.all_channels'), ...$shown];
        $languages = app(ContentLocaleResolver::class)->enabled($workspace);
        $origins = ProductLocalizedValueProvenance::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('product_id', $product->id)->get()
            ->keyBy(static fn (ProductLocalizedValueProvenance $row): string => $row->field->value.'.'.$row->locale);
        $ownTexts = $own->keyBy(static fn (ProductChannelText $row): string => $row->connector_account_id.'.'.$row->field->value.'.'.$row->locale);
        $proposals = ProductTextProposal::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('product_id', $product->id)
            ->whereIn('state', [TextProposalState::Proposed, TextProposalState::LeftOut, TextProposalState::Accepted])->oldest()->get()
            ->groupBy(static fn (ProductTextProposal $row): string => $row->connector_account_id.'.'.$row->field->value.'.'.$row->locale);
        $view = $writer->views($workspace, [(int) $product->id])[$product->id] ?? null;
        $outdated = app(TextWork::class)->outdated($workspace, $proposals->flatten(1), $view === null ? [] : [(int) $product->id => $view]);
        $texts = [];

        foreach (array_keys($channels) as $channel) {
            foreach ($languages as $locale) {
                foreach (ContentRule::texts() as $rule) {
                    $key = $rule->value.'.'.$locale;
                    $row = $channel === '' ? $origins->get($key) : $ownTexts->get($channel.'.'.$key);
                    $text = $channel === '' ? ($product->{$rule->field()->translationsColumn()}[$locale] ?? null) : $row?->text;
                    $found = $proposals->get($channel.'.'.$key, collect());
                    $texts[$channel][$locale][$rule->value] = [
                        'text' => $text,
                        'origin' => $text === null ? null : $row?->origin->value,
                        'proposal' => $proposal = $found->where('state', TextProposalState::Proposed)->last()
                            ?? ($text === null ? $found->where('state', TextProposalState::LeftOut)->last() : null),
                        // Written from data that has changed since.
                        'isOutdated' => $proposal !== null && in_array($proposal->id, $outdated, true),
                        // Only the text that is still there can be taken back.
                        'accepted' => $found->where('state', TextProposalState::Accepted)->where('text', $text)->last(),
                    ];
                }
            }
        }

        return new self(
            $languages, $channels, $rules->for($workspace, [$product])[$product->id], $texts,
            $view === null ? [] : array_values($writer->facts($workspace, $view)),
            ProductTextRun::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNull('finished_at')
                ->get(['pending_ids', 'current_product_id'])
                ->contains(static fn (ProductTextRun $run): bool => in_array((int) $product->id, [...$run->pending_ids, $run->current_product_id], true)),
        );
    }

    /** Wants a decision of a person in this channel or language. */
    public function waits(?string $channel, ?string $locale = null): bool
    {
        foreach ($this->texts[$channel ?? ''] as $language => $texts) {
            if (($locale === null || $locale === $language) && array_any($texts, static fn (array $text): bool => $text['proposal']?->state === TextProposalState::Proposed)) {
                return true;
            }
        }

        return false;
    }
}
