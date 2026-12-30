<?php

/**
 * Words that change what a page states, in the languages of pages. Data only: a new language is a few words here, not code.
 * Every entry is a piece of a regular expression for a whole word.
 */
return [
    // Right before the words of a quote: «без амортизації» does not state «амортизація».
    'denied_before' => 'не|ні|без|нет|no|not|non|without|ohne|kein\p{L}*|nicht|bez|nie|sans|senza|sin|zonder|geen|niet|ne|fără|nu|sem|não',

    // Right after them: «Бічний захист: ні», «rain cover not included».
    'denied_after' => 'не|ні|нет|немає|нема|відсутн\p{L}*|отсутств\p{L}*|no|not|none|nein|nicht|nie|brak|non|nee|niet|geen|não|nu|ne|absent',

    // The number zero said in words, by the family of the unit.
    'zero' => ['age' => 'народжен\p{L}*|рожден\p{L}*|новонароджен\p{L}*|новорожден\p{L}*|newborns?|birth|geburt|neugeboren\p{L}*|urodzen\p{L}*|noworod\p{L}*|naissance|nascita|nacimiento|geboorte|narozen\p{L}*|narodzen\p{L}*|naștere|születés\p{L}*|nascimento|doğum\p{L}*|födsel\p{L}*|рождени\p{L}*'],

    'minus' => 'мінус|минус|minus|moins|meno|menos',

    // Words between a number and its unit.
    'scales' => [1000 => 'тис|тыс|thousand|tsd|tys|mille|mila|mil', 1000000 => 'млн|million\p{L}*|mln|mio'],

    'yes' => 'yes|true|1|так|да|є|есть|ja|tak|oui|sì|sí|si|sim|ano|da|igen|evet',
    'no' => 'no|false|0|ні|нет|немає|nein|nie|non|nee|não|ne|nu|nem|hayır',
];
