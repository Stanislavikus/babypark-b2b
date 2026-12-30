<?php

/**
 * Words that change what a page states, in the languages of pages. Data only: a new language is a few words here, not code.
 * Every entry is a piece of a regular expression for a whole word.
 */
return [
    // A verb or an answer is denied: «не підходить», «isn't included».
    'denies' => 'не|ні|нет|not|cannot|\p{L}+n[\'’]t|nicht|nie|non|pas|niet|não|nu|nem|ikke|inte|unsuitable|непридатн\p{L}*|непригодн\p{L}*|неможлив\p{L}*|невозможн\p{L}*',

    // A thing is denied: «без дощовика», «no rain cover».
    'without' => 'без|no|without|ohne|kein\p{L}*|bez|brak|sans|senza|sin|zonder|geen|fără|sem|nélkül|uden|utan',

    // Right before a value: «не шкіра», «without paint». No answers here: in «Кошик: ні Колір: сірий» the answer is about the basket.
    'ahead' => 'не|без|not|no|without|ohne|kein\p{L}*|nicht|bez|sans|senza|sin|zonder|geen|niet|fără|sem|não',

    // Said of a thing or of a whole list: it does not come with the product.
    'absent' => 'не\s+(?:вход\p{L}*|включен\p{L}*|дода[єю]т\p{L}*|постача\p{L}*|(?:в|у)\s+комплект\p{L}*)|немає|нема|відсутн\p{L}*|отсутств\p{L}*|окремо|отдельно|(?:опційн|опціональн|опциональн)\p{L}*|за\s+доплату|not\s+(?:be\s+)?(?:included|supplied|provided|available)|(?:is|are|does|do)n[\'’]t\s+(?:included?|supplied|provided|available)|excluded|absent|missing|separately|optional\p{L}*|nicht\s+(?:enthalten|inklusive|im\s+lieferumfang)|separat|fehlt|brak|osobno|oddzielnie|non\s+(?:incluso|inclus\p{L}*)|no\s+incluid\p{L}*|niet\s+inbegrepen',

    // Nobody knows: neither yes nor no.
    'unknown' => 'не\s+(?:вказан|зазначен|указан|відом|известн)\p{L}*|(?:немає|нет|no)\s+(?:даних|данных|інформації|информации|data|information)|not\s+(?:specified|stated|known)|unknown|n\/a|nicht\s+angegeben|unbekannt|nie\s+podano|non\s+(?:specificato|précisé)',

    // Looks like a denial and is none.
    'no_denial' => '(?:немає|нема|нет|не)\s+(?:(?:в|у)\s+(?:наявності|наличии)|на\s+складі|на\s+складе|(?:\p{L}+\s+)?(?:відгук|отзыв|пропозиц|предложен)\p{L}*)|out\s+of\s+stock|not\s+in\s+stock|no\s+reviews|не\s+(?:повин|долж)\p{L}*\s+(?:бути\s+|быть\s+)?(?:перевищ|превыш|більш|больш|вищ|выш|менш|меньш)\p{L}*|не\s+(?:тільки|лише|только|лишь|більш\p{L}*|менш\p{L}*|бол\p{L}*|мен\p{L}*|вищ\p{L}*|нижч\p{L}*|выше|ниже|перевищ\p{L}*|превыш\p{L}*|раніше|ранее|пізніше|враховуючи|включаючи|учитывая|включая)|not\s+(?:only|more|less|over|exceed\p{L}*|including|counting)|no\s+(?:more|less|later|earlier)\s+than|(?:does|do|must|should)n[\'’]t\s+exceed|nicht\s+(?:nur|mehr|weniger|über)|nie\s+(?:tylko|więcej|mniej|przekracza)|non\s+(?:solo|più|oltre)|no\s+(?:sólo|solo|más)|pas\s+(?:seulement|plus)|niet\s+(?:alleen|meer)',

    // Before a number, makes it a limit even in a denial: «not for children over 22 kg».
    'limit' => 'понад|більше|вище|старше|важче|менше|молодше|свыше|более|больше|выше|тяжелее|меньше|младше|over|above|under|below|(?:more|less|older|younger|heavier)\s+than|über|unter|powyżej|poniżej|oltre|sotto|plus\s+de|moins\s+de|más\s+de|menos\s+de|boven|onder',

    // Starts a statement about something else: «не шкіра а тканина».
    'contrast' => 'а|але|але\s+й|но|зато|проте|but|however|sondern|aber|ale|lecz|mais|ma|pero|sino|maar',

    // Signs that answer in a table.
    'yes_signs' => '[+✓✔☑✅]\x{FE0F}?',
    'no_signs' => '[−–—✗✘✕✖❌☒-]\x{FE0F}?',

    // The number zero said in words, by the family of the unit.
    'zero' => ['age' => 'народж\p{L}*|рожден\p{L}*|birth|geburt|urodzen\p{L}*|naissance|nascita|nacimiento|geboorte|narozen\p{L}*|narodzen\p{L}*|naștere|nascimento|doğum\p{L}*|födsel\p{L}*|рождени\p{L}*'],

    // Says the same with no word «from».
    'newborn' => 'перших\s+(?:днів|дні)|первых\s+дней|first\s+days?|ersten\s+tage?n?|premiers\s+jours|pierwszych\s+dni|новонароджен\p{L}*|новорожден\p{L}*|newborns?|neugeboren\p{L}*|noworod\p{L}*|nouveau-nés?|neonat\p{L}*|recién\s+nacid\p{L}*|pasgeboren\p{L}*|novorozen\p{L}*',

    // What says that an age starts there; «6 months after birth» and «birth weight» do not.
    'from' => 'від|з|із|зі|с|от|from|since|ab|von|seit|od|dès|depuis|de|dalla|desde|vanaf|sinds|la|do|di',

    // Endings after a number: «6-ти місяців», «4-х лет», «5th».
    'endings' => 'ти|х|й|м|ої|го|ми|мя|ть|th|st|nd|rd',

    'minus' => 'мінус|минус|minus|moins|meno|menos',

    // Words between a number and its unit.
    'scales' => [1000 => 'тис|тыс|thousand|tsd|tys|mille|mila|mil', 1000000 => 'млн|million\p{L}*|mln|mio'],

    'yes' => 'yes|true|1|так|да|є|есть|ja|tak|oui|sì|sí|si|sim|ano|da|igen|evet',
    'no' => 'no|none|false|0|ні|нет|немає|nein|nie|non|nee|não|ne|nu|nem|hayır',
];
