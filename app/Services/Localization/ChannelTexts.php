<?php

namespace App\Services\Localization;

use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\ProductChannelText;
use App\Services\Localization\Exceptions\LocalizedValueException;
use App\Support\Fields\FieldLimits;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Texts of a product written for one channel. They are laid over the common texts when the product is checked for that
 * channel or sent to it; the product itself is not changed.
 */
final class ChannelTexts
{
    public function __construct(private readonly ContentLocaleResolver $locales) {}

    /** @return Collection<int, ProductChannelText> */
    public function of(string $workspaceId, int $productId, ?string $connectorAccountId = null): Collection
    {
        return ProductChannelText::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('product_id', $productId)
            ->when($connectorAccountId !== null, static fn ($query) => $query->where('connector_account_id', $connectorAccountId))
            ->get();
    }

    /**
     * The products as the channel gets them. Never save them after this.
     *
     * @param  iterable<Product>  $products
     */
    public function lay(string $workspaceId, string $connectorAccountId, iterable $products): void
    {
        $products = collect($products)->keyBy(static fn (Product $product): int => (int) $product->getKey());
        $texts = $products->isEmpty() ? collect() : ProductChannelText::withoutWorkspaceScope()->where('workspace_id', $workspaceId)
            ->where('connector_account_id', $connectorAccountId)->whereIntegerInRaw('product_id', $products->keys()->all())->get();
        if ($texts->isEmpty()) {
            return;
        }
        $primary = $this->locales->primary($workspaceId);

        foreach ($texts as $text) {
            $product = $products[$text->product_id];
            $column = $text->field->translationsColumn();
            $product->setAttribute($column, [...(array) $product->getAttribute($column), $text->locale => $text->text]);
            if ($text->locale === $primary) {
                $product->setAttribute($text->field->projectionColumn(), $text->text);
            }
        }
    }

    /** An empty text removes the own one, and the channel gets the common text again. */
    public function set(Product $product, string $connectorAccountId, LocalizedProductField $field, string $locale, string $text, LocalizedValueOrigin $origin, ?int $actorId): void
    {
        $workspaceId = (string) $product->workspace_id;
        $this->locales->assertEnabled($workspaceId, $locale);
        ConnectorAccount::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->findOrFail($connectorAccountId);
        $limit = FieldLimits::hard($field->limitCode());
        if ($limit !== null && mb_strlen($text) > $limit) {
            throw LocalizedValueException::valueTooLong($field->value, mb_strlen($text), $limit);
        }

        $key = ['workspace_id' => $workspaceId, 'product_id' => $product->getKey(), 'connector_account_id' => $connectorAccountId, 'field' => $field, 'locale' => $locale];
        DB::transaction(static function () use ($workspaceId, $product, $key, $text, $origin, $actorId): void {
            // The same lock as for common texts, so a decision about a proposal never writes over a newer text of a person.
            Product::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereKey($product->getKey())->lockForUpdate()->firstOrFail(['id']);
            trim($text) === ''
                ? ProductChannelText::withoutWorkspaceScope()->where($key)->delete()
                : ProductChannelText::withoutWorkspaceScope()->updateOrCreate($key, ['text' => $text, 'origin' => $origin, 'confirmed_by_user_id' => $actorId]);
        }, 3);
    }
}
