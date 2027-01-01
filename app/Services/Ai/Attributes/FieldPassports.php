<?php

namespace App\Services\Ai\Attributes;

use App\Models\AiModel;
use App\Models\Workspace;
use App\Services\Ai\AiCall;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\BuyerVoice\VoiceModel;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/** Asks once per product type what its characteristics mean; the answer serves every later product of the type (ADR-108). */
final class FieldPassports
{
    private const string VERSION = 'attribute-passport-3';

    /** Fields in one request: an answer about more of them would not fit. */
    private const int PORTION = 25;

    private const string INSTRUCTIONS = <<<'TEXT'
        These are fields of one product type in a shop catalogue. You prepare a passport of every field once; programs then use it for every product of this type. Give one item in `fields` for every field:
        - `from`: where its value can be proven. "compatibility": the field says whether the product works together with another kind of product (can be mounted on it, needs an adapter, takes its battery), so the page of that other thing can prove it. "test": the field is the score or rating of one laboratory or tester, and the name of the field names it. A standard or a norm the product complies with is no such result. "origin": the country or place where the product is made; not the country of the brand. "shop": the field is no property of the product as it was made but belongs to the shop, its price list or its software: any price or cost, dates of a record or of an offer, labels of pictures, a layout, stock, delivery, a technical flag, a text the shop writes itself. "product": every other field, also sizes, weights, materials, ages, countries and functions.
        - `meaning`: one short English sentence: what exactly is meant, and with which similar thing it must not be confused.
        - `words`: 2 to 4 words a shop writes for it in a table of characteristics, in the language of the given code.
        - `english`: the same in English.
        - `laboratory`: only for "test": the laboratory exactly as the name of the field writes it. Otherwise empty.
        - `where`: only for "compatibility" and "test": 2 to 5 English words that find the page of that other side, without the name of the product. Otherwise empty.
        TEXT;

    public function __construct(private readonly ResearchMemory $memory) {}

    /**
     * @param  list<AttributeField>  $fields
     * @return array<string, FieldPassport> by the code of the field
     *
     * @throws AiCallFailed
     */
    public function of(Workspace $workspace, array $fields, AiModel $model, string $language): array
    {
        $passports = [];
        $known = array_column($fields, null, 'code');
        foreach (array_chunk($fields, self::PORTION) as $portion) {
            $answer = $this->memory->ask(self::call($workspace, $portion, $model, $language));
            foreach ((array) ($answer['fields'] ?? []) as $item) {
                $code = is_array($item) ? (string) ($item['field'] ?? '') : '';
                if (isset($known[$code])) {
                    $passports[$code] = new FieldPassport(
                        self::evidence($item, $known[$code]),
                        (string) ($item['meaning'] ?? ''), (string) ($item['words'] ?? ''), (string) ($item['english'] ?? ''), (string) ($item['where'] ?? ''),
                    );
                }
            }
        }

        return array_map(static fn (AttributeField $field): FieldPassport => $passports[$field->code] ?? new FieldPassport, array_column($fields, null, 'code'));
    }

    /**
     * One wrong word here would empty the field for the whole product type. A list of standards without a laboratory in its name is an
     * ordinary characteristic. A number stays a result: on a page of the product stands also what another laboratory has given.
     * What the shop has to know before it sells is not left to the shop by a guess.
     *
     * @param  array<string, mixed>  $item
     */
    private static function evidence(array $item, AttributeField $field): AttributeEvidence
    {
        $evidence = AttributeEvidence::tryFrom((string) ($item['from'] ?? '')) ?? AttributeEvidence::Product;

        return match (true) {
            $evidence === AttributeEvidence::Test => $field->options !== [] && ! VoiceModel::namesExactly($field->label, (string) ($item['laboratory'] ?? '')) ? AttributeEvidence::Product : $evidence,
            $evidence === AttributeEvidence::Shop => $field->required ? AttributeEvidence::Product : $evidence,
            default => $evidence,
        };
    }

    /** @param list<AttributeField> $fields */
    private static function call(Workspace $workspace, array $fields, AiModel $model, string $language): AiCall
    {
        return new AiCall(
            model: $model,
            workspaceId: (string) $workspace->id,
            task: AttributeResearch::TASK,
            instructions: self::INSTRUCTIONS,
            prompt: json_encode(['language' => $language, 'fields' => array_map(static fn (AttributeField $field): array => [
                'field' => $field->code, 'name' => $field->label, 'type' => $field->type, 'options' => array_slice(array_values($field->options), 0, 12),
            ], $fields)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            schema: static fn (JsonSchema $schema): array => ['fields' => $schema->array()->items($schema->object([
                'field' => $schema->string()->required(),
                'from' => $schema->string()->enum(array_column(AttributeEvidence::cases(), 'value'))->required(),
                'meaning' => $schema->string()->required(),
                'words' => $schema->string()->required(),
                'english' => $schema->string()->required(),
                'laboratory' => $schema->string()->required(),
                'where' => $schema->string()->required(),
            ]))->required()],
            maxOutputTokens: 8_000,
            promptVersion: self::VERSION,
        );
    }
}
