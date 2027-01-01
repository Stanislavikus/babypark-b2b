<?php

namespace App\Services\Ai\Names;

/**
 * Where a model ends and its colour begins, when a supplier writes both in Latin letters without a sign between them:
 * «Cruiserfix 3 Ruby Red». Other products of the same brand and type answer it. Without their answer the words stay
 * together as the supplier wrote them: a name is never split by a guess.
 */
final class SiblingModels
{
    /** @var array<string, array<string, array<string, true>>> brand and type => beginning => what follows it */
    private array $next = [];

    /** @var array<string, array<string, array<string, true>>> brand and type => «ruby red» => beginnings in front of it */
    private array $before = [];

    /** @var array<string, array<string, true>> brand and type => models a card states */
    private array $stated = [];

    /** @param iterable<array{NameFacts, NameProduct}> $products */
    public function __construct(iterable $products)
    {
        foreach ($products as [$facts, $product]) {
            $family = self::family($facts, $product);
            if ($family === null) {
                continue;
            }
            if (filled($product->model)) {
                $this->stated[$family][implode(' ', self::words($product->model))] = true;

                continue;
            }
            $model = self::words((string) $facts->model);
            $path = [...$model, ...self::words((string) $facts->originalColor)];
            foreach (array_keys($path) as $index) {
                if ($index > 0) {
                    $this->next[$family][implode(' ', array_slice($path, 0, $index))][$path[$index]] = true;
                }
            }
            if ($facts->originalColor !== null && count($model) > 1) {
                $this->before[$family][end($model).' '.mb_strtolower($facts->originalColor)][implode(' ', array_slice($model, 0, -1))] = true;
            }
        }
    }

    /** @param list<NameProduct> $products */
    public static function read(NameParser $parser, array $products): self
    {
        return new self((static function () use ($parser, $products): iterable {
            foreach ($products as $product) {
                $original = $product->original();
                if ($original !== null) {
                    yield [$parser->parse($original, $product), $product];
                }
            }
        })());
    }

    public function settle(NameFacts $facts, NameProduct $product): NameFacts
    {
        $words = preg_split('/\s+/u', (string) $facts->model, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $last = end($words);
        // A model of the card needs no guess, and a number never begins the name of a colour.
        if (filled($product->model) || $facts->originalColor === null || count($words) < 2 || preg_match('/^\p{Latin}[\p{Latin}\'-]*$/u', $last) !== 1) {
            return $facts;
        }
        $joined = '/(?<![\p{L}\p{N}])'.implode('\s+', array_map(static fn (string $word): string => preg_quote($word, '/'), $words)).'\s+'.preg_quote($facts->originalColor, '/').'(?![\p{L}\p{N}])/iu';
        if (preg_match('/^\p{Latin}/u', $facts->originalColor) !== 1 || preg_match($joined, (string) $product->original()) !== 1) {
            return $facts;
        }

        $family = self::family($facts, $product) ?? '';
        $model = implode(' ', self::words((string) $facts->model));
        $shorter = implode(' ', array_slice($words, 0, -1));
        if (isset($this->stated[$family][$model]) || count($this->next[$family][$model] ?? []) > 1) {
            return $facts;
        }
        $beginning = implode(' ', self::words($shorter));
        // The same two words after different models are the name of a colour: «Ruby Red».
        $isColor = isset($this->stated[$family][$beginning])
            || (count($this->next[$family][$beginning] ?? []) > 1
                && count($this->before[$family][mb_strtolower($last.' '.$facts->originalColor)] ?? []) > 1
                && ! $this->endsModel($family, mb_strtolower($last)));

        return $isColor
            ? $facts->withModel($shorter, $last.' '.$facts->originalColor)
            : $facts->withModel($facts->model.' '.$facts->originalColor, null);
    }

    /** «Tune Flex» comes in several colours, so «Flex» of «Live Flex Black» is not a part of a colour either. */
    private function endsModel(string $family, string $word): bool
    {
        return array_any($this->next[$family] ?? [], static fn (array $next, string|int $beginning): bool => count($next) > 1 && str_ends_with((string) $beginning, ' '.$word))
            || array_any(array_keys($this->stated[$family] ?? []), static fn (string|int $model): bool => str_ends_with((string) $model, ' '.$word));
    }

    private static function family(NameFacts $facts, NameProduct $product): ?string
    {
        $brand = filled($product->brand) ? $product->brand : $facts->brand;

        return $brand === null ? null : mb_strtolower($brand).'|'.($facts->type['id'] ?? '');
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('/\s+/u', mb_strtolower($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
