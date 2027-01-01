<?php

/**
 * Words that say what a number on a page is: an end of a range, a limit, or the state of the thing it measures. Data only: a new
 * language is a few words here, not code. Every entry is a piece of a regular expression for a whole word.
 */
return [
    'least' => 'мін|мінімальн\p{L}*|мінімум|мин|минимальн\p{L}*|минимум|min|minimum|minimal\p{L}*|mindest\p{L}*|minimaln\p{L}*|minim\p{L}{1,2}|mínim\p{L}{1,2}|не\s+менш\p{L}*|не\s+мен[ье]\p{L}*|(?:від|з|от|со?)\s+(?:яко|како|скільки|скольки)\p{L}*|at\s+least|not\s+less\s+than|mindestens|co\s+najmniej|au\s+moins|almeno',
    'most' => 'макс|максимальн\p{L}*|максимум|max|maximum|maximal\p{L}*|höchst\p{L}*|maksymaln\p{L}*|massim\p{L}{1,2}|máxim\p{L}{1,2}|не\s+більш\p{L}*|не\s+бол\p{L}*|перевищ\p{L}*|превыш\p{L}*|exceed\p{L}*|überschreit\p{L}*|przekracz\p{L}*|досяг\p{L}*|достиг\p{L}*|до\s+(?:яко|како)\p{L}*|not\s+more\s+than|no\s+more\s+than|höchstens|up\s+to|au\s+plus|fino\s+a|jusqu[\'’]à',

    // Short words that name an end only as the last word of the name of a field: «Вік_до (років)».
    'least_from_here' => 'від|от|from|ab|von|od|de|da|desde|vanaf',
    'most_from_here' => 'до|to|bis|do|à|a|hasta|tot',

    // Before a number.
    'from' => 'від|от|from|since|ab|von|od|dès|à\s+partir\s+de|desde|vanaf|з|із|с',
    'to' => 'до|по|to|till|until|bis|do|à|hasta|tot',
    'about' => 'приблизно|близько|примерно|около|прибл|ca|circa|approx|approximately|about|etwa|około|environ|(?:an?\s+)?(?:age|height|weight)(?:\s+of)?|(?:вік|возраст|зріст|зрост|рост|ваг|вес)\p{L}{0,3}',
    'least_signs' => '≥|>=|>',
    'most_signs' => '≤|<=|<',

    // The next word names what is left out of the number.
    'without' => 'без|without|excluding|excl\.?|ohne|bez|sans|senza|sin|sem|zonder|utan|uden',

    // Words of a name that mean the whole product and no part of it.
    'whole' => 'загальн\p{L}*|общ\p{L}{2,3}|габаритн\p{L}*|вироб\p{L}*|товар\p{L}*|издели\p{L}*|нетто|чист\p{L}*|total|overall|product|item|gesamt\p{L}*|produkt\p{L}*|całkowit\p{L}*',

    // Words of three letters and more in a name that name nothing.
    'small' => 'від|для|при|над|под|під|без|the|for|and|with|from|von|und|der|die|das|für|mit|per|les|des|pour|avec|del|della|con|para|dla|voor|van|het|een|met|допустим\p{L}*|дозволен\p{L}*|разрешен\p{L}*|рекомендован\p{L}*|allowed|permitted|permissible|recommended|zulässig\p{L}*|empfohlen\p{L}*',

    // One thing has other sizes and weights in each of them.
    'states' => [
        'folded' => 'складен\p{L}*|сложен\p{L}*|сложён\p{L}*|складанн\p{L}*|складыван\p{L}*|folded|collapsed|zusammengeklappt\p{L}*|gefaltet\p{L}*|złożon\p{L}*|złożeni\p{L}*|plié\p{L}*|chius\p{L}{1,2}|plegad\p{L}{1,2}|ingeklapt\p{L}*|složen\p{L}*',
        'unfolded' => 'розкладен\p{L}*|разложен\p{L}*|розгорнут\p{L}*|развернут\p{L}*|unfolded|aufgeklappt\p{L}*|aufgebaut\p{L}*|rozłożon\p{L}*|déplié\p{L}*|apert\p{L}{1,2}|desplegad\p{L}{1,2}|uitgeklapt\p{L}*|rozložen\p{L}*',
        'packed' => 'упаков\p{L}*|у?пакуван\p{L}*|коробк\p{L}*|коробц\p{L}*|брутто|packag\p{L}*|packed|carton|boxed|gross|verpack\p{L}*|opakowan\p{L}*|emballage|imballaggio|embalaje|verpakking|balení',
    ],
];
