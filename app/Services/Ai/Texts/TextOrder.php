<?php

namespace App\Services\Ai\Texts;

use App\Enums\LocalizedProductField;

/** Which texts of a product are wanted. Without an order: every missing one in every language, common for all channels. */
final readonly class TextOrder
{
    /**
     * @param  list<LocalizedProductField>  $fields
     * @param  ?list<string>  $languages  null = all languages of the shop
     * @param  bool  $withFilled  also proposes another text where one is written already
     * @param  ?string  $channelId  texts for one channel instead of the common ones
     * @param  string  $wishes  how the channel wants to be written for
     * @param  list<string>  $except  «field.language» that are not wanted
     * @param  ?array<string, list<string>>  $agreed  field => languages a person has agreed to pay for; null = no such limit
     */
    public function __construct(
        public array $fields = ProductTextWriter::FIELDS,
        public ?array $languages = null,
        public bool $withFilled = false,
        public ?string $channelId = null,
        public string $wishes = '',
        public array $except = [],
        public ?array $agreed = null,
    ) {}
}
