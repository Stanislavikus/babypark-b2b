<?php

namespace App\Services\Ai\Names;

/**
 * Tells the language of a short product text by its letters, then by the type words of the dictionary.
 * Null means "cannot tell": «Коляска Anex» is the same in Ukrainian and Russian.
 */
final class NameLanguage
{
    private const LETTERS = ['uk' => '/[іїєґ]/iu', 'ru' => '/[ыэъё]/iu', 'de' => '/[äöüß]/iu'];

    private readonly WordList $types;

    /** @param array<string, mixed> $settings */
    public function __construct(array $settings)
    {
        $this->types = new WordList($settings['types']);
    }

    public function detect(string $text): ?string
    {
        $text = NameParser::withoutLatinLookalikes($text);
        $found = array_keys(array_filter(self::LETTERS, static fn (string $letters): bool => preg_match($letters, $text) === 1));
        if ($found !== []) {
            return count($found) === 1 ? $found[0] : null;
        }
        $type = $this->types->take($text);
        $locales = $type === null ? [] : array_keys(array_filter(
            $type['words'],
            static fn (string $words): bool => in_array(mb_strtolower($type['found']), array_map(trim(...), explode('/', mb_strtolower($words))), true),
        ));

        return count($locales) === 1 ? $locales[0] : null;
    }
}
