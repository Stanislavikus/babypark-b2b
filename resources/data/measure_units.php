<?php

/**
 * Units of measure the platform knows from the first day. Data only: a new spelling or unit is a line here, not code.
 *
 * Factors are not written here: ICU, which PHP has, carries the conversion table of Unicode CLDR (units.xml) and the names in
 * every language. A factor stands here only where ICU has none or renames the unit between versions.
 * The table adds what CLDR does not have: which units a shop compares, and how suppliers write them.
 *
 * quantities: what the words of a label measure. families => label (Ukrainian, for the screen), units:
 *   id => [id in CLDR or null, also => spellings in any language, languages => words of one language only,
 *          symbols => what is shown where CLDR has no short name or an unusual one, names => words of the dictionary of product
 *          names (uk, ru, en, de, supplier spellings; forms after a slash follow the number)]
 *
 * Case is kept («MHz» is not «mHz»). Dots, spaces, «·» and «^» inside a spelling do not matter, nor «²» against «2».
 */
return [
    // Spellings that mean a unit only when the label itself tells the family: «Час роботи, мин», but not «Вага (мин)».
    'only_with_hint' => ['min', 'Min', 'MIN', 'мин', 'Мин', 'мін', 'Мін', 'р', 'j', 'J', 'y', 'K', 'К', 'c', 'C', 'С', 'F', 'D', 'a', 'A', 'А', 'L', 'nm', 'нм', 'ct', 'st', 'St'],

    // «Mb» is written for bits and for bytes, «CD» is a carat only to ICU: a person decides.
    'never' => ['Kb', 'Mb', 'Gb', 'Tb', 'CD'],

    // Last part of the code of a field, when its labels name nothing.
    'code_suffixes' => [
        'mm' => 'mm', 'cm' => 'cm', 'kg' => 'kg', 'lbs' => 'lb', 'ml' => 'ml', 'inches' => 'inch', 'mah' => 'mah', 'kwh' => 'kwh', 'kw' => 'kw',
        'watt' => 'w', 'watts' => 'w', 'rpm' => 'rpm', 'db' => 'db', 'months' => 'month', 'years' => 'year', 'hours' => 'h', 'minutes' => 'min', 'percent' => 'percent',
    ],

    /*
     * Words of a label => families (or single units) in which that is measured, the usual one first. A unit of anything else
     * contradicts the label: «Вага, см» has no unit. Read from the top, and a phrase that is found is not read again: «сила струму» is
     * a current and no force.
     */
    'quantities' => [
        ['колірн\S* температур|температур\S* (?:кольор|світл|цвет|свет)|цветов\S* температур|colou?r temperature|farbtemperatur|temperatura barw', ['color_temperature']],
        ['сил[аиу] струм|сил[аы] тока', ['current']],
        ['сил[аи] світл|сил[аы] света|luminous intensity', ['luminous_intensity']],
        ['сил[аи] (?:всмокт|втяг)|сил[аы] всас|suction', ['pressure', 'power', 'flow']],
        ['світлов\S* пот[іо]|светов\S* поток|світлопот|luminous flux|lichtstrom', ['light']],
        ['звуков\S* тиск|тиск\S* звук|звуков\S* давлен|sound pressure|schalldruck', ['sound', 'pressure']],
        ['оптичн\S* сил|оптическ\S* сил|діоптр|диоптр|diopt', ['optics']],
        ['водян\S* (?:стовп|столб)|water column|wassersäule', ['pressure']],
        ['(?:ємніст|об.?єм)\S* (?:акумулят|батаре)|[её]мкост\S* (?:аккум|батаре)|battery capacity|akkukapazität', ['charge', 'energy']],
        ['(?:об.?єм|об.?[её]м|розмір|размер|кількіст|количеств)\S* (?:\S+ )?(?:пам.?ят|накопич|накопит|диск)', ['data']],
        ['(?:кількіст|количеств|число)\S* (?:оберт|оборот)', ['rotation']],
        // A count of something has no kilograms, unlike «Кількість, кг» and «Кількість в упаковці, кг».
        ['(?:кількіст|количеств)\S*(?=\s(?!в\s|у\s|на\s)\p{L})|number of|anzahl|liczba', ['count']],
        ['(?:рік|год) випуск|год выпуск|year of', []],
        ['спожив|потребл|consum|verbrauch', ['power', 'energy', 'apparent_power', 'current', 'flow', 'volume']],
        ['довжин|глибин|діаметр|діагонал|радіус|зріст|ріст(?!\p{L})|длин|глубин|диаметр|диагонал|радиус|рост(?!\p{L})|length|depth|diameter|diagonal|radius|länge|tiefe|durchmesser|długoś|średnic|відстан|расстоян|distance|дальніст|дальност', ['length']],
        ['wavelength', ['length']],
        ['ширин|висот|высот|width|height|breite|höhe|szerokoś|wysokoś', ['length', 'picture']],
        ['товщин|толщин|thickness|dicke(?!\p{L})', ['length', 'fibre']],
        ['розмір|размер|габарит|size|größe|rozmiar|dimension', ['length', 'picture', 'area', 'data']],
        ['навантаж|нагрузк|вантаж|грузоподъ|load', ['mass', 'force', 'power', 'apparent_power']],
        ['ваг[аиоу]|вагою|мас[аиоу](?!\p{L})|масс[аы]|вес(?!\p{L})|веса|weight|mass(?!\p{L})|gewicht|ciężar|waga|masa(?!\p{L})', ['mass', 'density']],
        ['білк|жирн|жир[иуі]?(?!\p{L})|вуглевод|цук[ор]|клітковин|сіль(?!\p{L})|белк|белок|білок|углевод|сахар|соль(?!\p{L})|клетчатк|protein|fat(?!\p{L})|sugar|carb', ['mass', 'share', 'concentration']],
        ['ємніст|[её]мкост|місткіст|вместим|вместит|capacity|pojemnoś', ['volume', 'charge', 'energy', 'data', 'mass', 'count', 'power']],
        ['volume(?!\p{L})', ['volume', 'sound']],
        ['об.?єм|об.?[её]м|літраж|литраж|volumen|inhalt|objętoś', ['volume']],
        ['площ|area(?!\p{L})|fläche|powierzchni', ['area']],
        ['щільн|густин|плотн|density|dichte', ['density', 'concentration', 'print']],
        ['вологіст|влажн|humidity', ['share']],
        ['вік(?!\p{L}|о)|віку|віком|возраст|гарант|warranty|guarantee|garantie|gwaranc|age(?!\p{L})|alter(?!\p{L})|wiek|(?:строк|термін|срок)\S* (?:служб|придатн|годн|експл|экспл)|lifespan|shelf life', ['age', 'day', 'week']],
        ['час(?!\p{L}|т)|часу|тривал|врем|длительн|продолжит|time|duration|dauer|zeit|czas', ['time']],
        ['потужн|мощност|power|wattage|leistung|moc(?!\p{L})', ['power', 'apparent_power']],
        ['напруг|напряж|вольтаж|voltage|spannung|napięci', ['voltage']],
        ['струм|ток(?!\p{L})|тока(?!\p{L})|current|amperage|strom(?!\p{L})|prąd', ['current']],
        ['енерг|энерг|калорій|калорий|energ|calor|kalori|brennwert', ['energy']],
        ['швидк|скорост|speed|geschwindigkeit|prędkoś', ['speed', 'rotation', 'data_rate', 'rate', 'flow', 'operations']],
        ['частот|frequen|frequenz|częstotl', ['frequency', 'rate', 'rotation']],
        ['оберт|оборот|обертанн|вращен|rotation|drehzahl|obrot', ['rotation', 'frequency']],
        ['продуктивн|производительн|витрат|расход|flow', ['flow', 'volume', 'power', 'mass', 'length', 'area']],
        ['тиск|давлен|pressure|druck(?!\p{L})|ciśnien', ['pressure']],
        ['крутн|крутящ|момент|torque|drehmoment', ['torque']],
        ['сил[аиу](?!\p{L})|зусилл|усили|force|kraft(?!\p{L})', ['force']],
        ['температур|temperatur', ['temperature']],
        ['кут(?!\p{L})|кута|нахил|угол|угла|наклон|поворот|angle|tilt|winkel|kąt', ['angle', 'share']],
        ['яскрав|яркост|brightness', ['luminance', 'light', 'share']],
        ['освітлен|освещ[её]нн|illuminance', ['illuminance']],
        ['опір|імпеданс|сопротивл|импеданс|resist|impedan|widerstand', ['resistance']],
        ['шум|гучн|громк|noise|loudness|lautstärke|hałas', ['sound', 'share']],
        ['роздільн|разрешен|resolution|auflösung', ['picture', 'print']],
        ['кількіст|кіл-сть|к-сть|количеств|кол-во|число(?!\p{L})|quantity|count(?!\p{L})|ilość', ['count', 'mass', 'volume', 'data']],
        ['номер|рейтинг|rating|індекс|индекс|index|клас(?!\p{L}|и)|класс(?!\p{L}|и)|class(?!\p{L})|коефіцієнт|коэффициент|порядок', []],
    ],

    // Things rather than quantities: they settle a word with two meanings, but any other unit may follow too.
    'things' => [
        ['акумулят|аккумулят|батаре|battery|akku|batteri', ['charge']],
        ['пам.?ят|память|накопич|накопит|memory|storage|speicher|pamię', ['data']],
        ['зарядк|заряджанн|таймер|автономн|timer|runtime', ['time']],
        ['порці|порци|фасув|фасов|нетто|брутто|упаков', ['mass', 'volume']],
        ['ламп|lamp', ['power']],
        ['світл|свет|light', ['light']],
        ['нагрів|нагрев|охолодж|охлажд', ['temperature']],
    ],

    'families' => [
        'length' => [
            'label' => 'Довжина',
            'units' => [
                'mm' => ['millimeter', 'names' => ['мм', 'мм', 'mm', 'mm']],
                'cm' => ['centimeter', 'names' => ['см', 'см', 'cm', 'cm']],
                'm' => ['meter', 'names' => ['м', 'м', 'm', 'm'], 'also' => ['м.п.', 'пог.м', 'пог. м', 'п.м.', 'mtr']],
                'dm' => ['decimeter'],
                'km' => ['kilometer'],
                'inch' => ['inch', 'names' => ['дюйм/дюйми/дюймів', 'дюйм/дюйма/дюймов', 'in', 'Zoll', 'inch,″']],
                'ft' => ['foot', 'also' => ['′']],
                'yd' => ['yard'],
                'mi' => ['mile'],
                'um' => ['micrometer', 'also' => ['um', 'мкм', 'микрон', 'мікрон', 'micron', 'microns']],
                'nanometer' => ['nanometer'],
            ],
        ],
        'mass' => [
            'label' => 'Маса',
            'units' => [
                'ug' => ['microgram', 'also' => ['ug', 'mcg', 'мкг']],
                'mg' => ['milligram'],
                'g' => ['gram', 'names' => ['г', 'г', 'g', 'g', 'гр'], 'also' => ['gr', 'грам', 'граммов', 'gms']],
                'kg' => ['kilogram', 'names' => ['кг', 'кг', 'kg', 'kg'], 'also' => ['kgs', 'килограммов', 'кило', 'кіло', 'kilo', 'kilos']],
                't' => ['tonne', 'factor' => 1000.0, 'like' => 'kilogram', 'symbols' => ['uk' => 'т', 'ru' => 'т', 'en' => 't'], 'also' => ['тн', 'тонна', 'тонни', 'тонн', 'тонны', 'tonnes']],
                'oz' => ['ounce', 'also' => ['ozs', 'унц']],
                'lb' => ['pound', 'also' => ['lbs', 'фунт', 'фунти', 'фунта']],
                'st' => ['stone'],
                'ct' => ['carat', 'symbols' => ['uk' => 'кар', 'ru' => 'кар', 'en' => 'ct'], 'also' => ['ct', 'карат', 'карати', 'каратів', 'каратов']],
            ],
        ],
        'volume' => [
            'label' => 'Обʼєм',
            'units' => [
                'ml' => ['milliliter', 'names' => ['мл', 'мл', 'ml', 'ml']],
                'cl' => ['centiliter', 'also' => ['сл']],
                'dl' => ['deciliter', 'also' => ['дл']],
                'l' => ['liter', 'names' => ['л', 'л', 'l', 'l', 'Л,L'], 'also' => ['ltr', 'lt', 'литр', 'літр', 'litre', 'litres']],
                'cm3' => ['cubic-centimeter', 'also' => ['cc', 'ccm', 'куб.см', 'куб см', 'cu cm']],
                'dm3' => ['cubic-decimeter'],
                'm3' => ['cubic-meter', 'also' => ['cbm', 'куб.м', 'куб м', 'кубометр', 'кубометри', 'кубометров', 'cu m']],
                'fl_oz' => ['fluid-ounce', 'also' => ['fl oz', 'жидк. унция', 'жидких унций', 'рідка унція']],
                'cup' => ['cup'],
                'pint' => ['pint'],
                'quart' => ['quart'],
                'gal' => ['gallon', 'also' => ['гал', 'галлон', 'галлона', 'галлонов', 'галон']],
                'tsp' => ['teaspoon', 'also' => ['ч.л.']],
                'tbsp' => ['tablespoon', 'also' => ['ст.л.']],
                'cu_in' => ['cubic-inch', 'also' => ['cu in']],
                'cu_ft' => ['cubic-foot', 'also' => ['cu ft']],
            ],
        ],
        'area' => [
            'label' => 'Площа',
            'units' => [
                'mm2' => ['square-millimeter', 'also' => ['кв.мм', 'sq mm']],
                'cm2' => ['square-centimeter', 'also' => ['кв.см', 'sq cm', 'qcm']],
                'm2' => ['square-meter', 'also' => ['кв.м', 'sq m', 'sqm', 'qm']],
                'in2' => ['square-inch', 'also' => ['sq in', 'кв.дюйм']],
                'ft2' => ['square-foot', 'also' => ['sq ft', 'sqft', 'кв.фут']],
                'ha' => ['hectare'],
                'are' => ['are', 'factor' => 100.0, 'like' => 'square-meter', 'symbols' => ['uk' => 'сот.', 'ru' => 'сот.', 'en' => 'a'], 'also' => ['сотка', 'сотки', 'соток']],
                'acre' => ['acre'],
            ],
        ],
        'density' => [
            'label' => 'Поверхнева щільність',
            'units' => [
                'g_m2' => ['gram-per-square-meter', 'also' => ['gsm', 'гсм', 'гр/м²', 'г/кв.м', 'гр/кв.м']],
                'oz_yd2' => ['ounce-per-square-yard', 'symbols' => ['en' => 'oz/yd²'], 'also' => ['oz/yd²']],
            ],
        ],
        'concentration' => [
            'label' => 'Концентрація і густина',
            'units' => [
                'g_l' => ['gram-per-liter'],
                'mg_l' => ['milligram-per-liter'],
                'g_ml' => ['gram-per-milliliter'],
                'g_cm3' => ['gram-per-cubic-centimeter'],
                'kg_m3' => ['kilogram-per-cubic-meter'],
            ],
        ],
        'fibre' => [
            'label' => 'Товщина нитки',
            'units' => [
                'den' => [null, 'factor' => 1.0, 'symbols' => ['uk' => 'DEN', 'en' => 'DEN'], 'also' => ['den', 'ден', 'denier', 'деньє']],
                'tex' => [null, 'factor' => 9.0, 'symbols' => ['uk' => 'текс', 'ru' => 'текс', 'en' => 'tex']],
                'dtex' => [null, 'factor' => 0.9, 'symbols' => ['uk' => 'дтекс', 'ru' => 'дтекс', 'en' => 'dtex']],
            ],
        ],
        'warmth' => [
            'label' => 'Теплоізоляція тканини',
            'units' => [
                'tog' => [null, 'factor' => 1.0, 'symbols' => ['en' => 'TOG'], 'also' => ['tog', 'тог', 'ТОГ']],
            ],
        ],
        'age' => [
            'label' => 'Вік і гарантія',
            'units' => [
                // «г» of a Russian label is a gram or a year: the label decides, else a person.
                'month' => ['month', 'names' => ['місяць/місяці/місяців', 'месяц/месяца/месяцев', 'month/months', 'Monat/Monate', 'міс,мес'], 'also' => ['міс+', 'мес+', 'м-ців', 'mo', 'mos', 'mth', 'mths', 'Mon', 'm+']],
                'year' => ['year', 'names' => ['рік/роки/років', 'год/года/лет', 'year/years', 'Jahr/Jahre', 'року'], 'also' => ['yr', 'yrs', 'y.o.', 'рок', 'роки+', 'років+', 'лет+'], 'languages' => ['ru' => ['г', 'гг'], 'uk' => ['р', 'рр'], 'en' => ['y'], 'de' => ['J']]],
            ],
        ],
        'time' => [
            'label' => 'Час',
            'units' => [
                'ms' => ['millisecond'],
                's' => ['second', 'also' => ['сек', 'sec', 'secs', 's']],
                'min' => ['minute', 'also' => ['min', 'mins', 'мин', 'хв', 'мін']],
                'h' => ['hour', 'also' => ['h', 'hr', 'hrs', 'годин', 'ч'], 'languages' => ['uk' => ['год']]],
                'day' => ['day', 'also' => ['днів', 'дн', 'дні', 'день', 'дней', 'дня', 'доба', 'діб', 'сутки', 'суток']],
                'week' => ['week', 'also' => ['тижд', 'нед', 'wks']],
            ],
        ],
        'count' => [
            'label' => 'Кількість',
            'units' => [
                'pcs' => ['item', 'names' => ['шт', 'шт', 'pcs', 'Stk.', 'stk'], 'symbols' => ['uk' => 'шт', 'ru' => 'шт', 'en' => 'pcs', 'de' => 'Stk.', 'pl' => 'szt.'], 'also' => ['шт', 'штук', 'штуки', 'pc', 'pieces', 'piece', 'pce', 'ea', 'Stück', 'од', 'одиниць', 'ед', 'единиц', 'units', 'szt', 'предметів', 'предметов']],
                'pair' => [null, 'factor' => 2.0, 'like' => 'item', 'symbols' => ['uk' => 'пар', 'ru' => 'пар', 'en' => 'pairs', 'de' => 'Paar', 'pl' => 'par'], 'also' => ['пара', 'пари', 'пары', 'pair', 'prs']],
                'dozen' => [null, 'factor' => 12.0, 'like' => 'item', 'symbols' => ['uk' => 'дюжин', 'ru' => 'дюжин', 'en' => 'dozen', 'de' => 'Dutzend', 'pl' => 'tuzin'], 'also' => ['дюжина', 'dz', 'doz']],
            ],
        ],
        'share' => [
            'label' => 'Частка',
            'units' => [
                'percent' => ['percent', 'also' => ['%', 'проц', 'відс', 'pct']],
                'permille' => ['permille', 'also' => ['‰']],
                'ppm' => ['permillion', 'factor' => 1e-6, 'also' => ['ppm']],
            ],
        ],
        'power' => [
            'label' => 'Потужність',
            'units' => [
                'mw' => ['milliwatt'],
                'w' => ['watt', 'names' => ['Вт', 'Вт', 'W', 'W'], 'also' => ['w', 'ват', 'ватт', 'watts']],
                'kw' => ['kilowatt'],
                'megawatt' => ['megawatt'],
                // CLDR prints both as «л.с.», though the metric one, used in Europe, is 1.4 % smaller.
                'hp' => [null, 'factor' => 745.6998715822702, 'like' => 'watt', 'symbols' => ['en' => 'hp'], 'also' => ['bhp', 'HP', 'horsepower']],
                'ps' => [null, 'factor' => 735.49875, 'like' => 'watt', 'symbols' => ['uk' => 'к.с.', 'ru' => 'л.с.', 'en' => 'PS', 'pl' => 'KM']],
                'btu_h' => ['british-thermal-unit-per-hour', 'symbols' => ['en' => 'BTU/h'], 'also' => ['BTU/h', 'BTU/год', 'БТЕ/год', 'btu/hr']],
            ],
        ],
        'apparent_power' => [
            'label' => 'Повна потужність',
            'units' => [
                'va' => ['volt-ampere', 'symbols' => ['uk' => 'ВА', 'ru' => 'ВА', 'en' => 'VA'], 'also' => ['В·А']],
                'kva' => ['kilovolt-ampere', 'symbols' => ['uk' => 'кВА', 'ru' => 'кВА', 'en' => 'kVA'], 'also' => ['кВ·А']],
            ],
        ],
        'voltage' => [
            'label' => 'Напруга',
            'units' => [
                'mv' => ['millivolt', 'also' => ['мВ', 'mV']],
                'v' => ['volt', 'names' => ['В', 'В', 'V', 'V'], 'also' => ['volts', 'VAC', 'VDC', 'V AC', 'V DC']],
                'kv' => ['kilovolt', 'also' => ['кВ', 'kV']],
            ],
        ],
        'current' => [
            'label' => 'Струм',
            'units' => [
                'ua' => ['microampere', 'also' => ['uA', 'мкА', 'µA']],
                'ma' => ['milliampere', 'also' => ['мА', 'mA']],
                'a' => ['ampere', 'also' => ['amp', 'amps', 'А', 'ампер']],
            ],
        ],
        'charge' => [
            'label' => 'Ємність акумулятора',
            'units' => [
                'mah' => ['milliampere-hour', 'names' => ['мА·год', 'мА·ч', 'mAh', 'mAh', 'мач,маг,мАгод'], 'symbols' => ['uk' => 'мА·год', 'ru' => 'мА·ч', 'en' => 'mAh'], 'also' => ['мАч', 'мАг', 'мАг']],
                'ah' => ['ampere-hour', 'symbols' => ['uk' => 'А·год', 'ru' => 'А·ч', 'en' => 'Ah'], 'also' => ['Аг']],
            ],
        ],
        'energy' => [
            'label' => 'Енергія',
            'units' => [
                'j' => ['joule'],
                'kj' => ['kilojoule'],
                'mj' => ['megajoule'],
                'cal' => ['calorie', 'also' => ['кал']],
                'kcal' => ['kilocalorie', 'also' => ['ккал', 'kcal', 'Cal']],
                'mwh' => ['milliwatt-hour', 'symbols' => ['uk' => 'мВт·год', 'ru' => 'мВт·ч', 'en' => 'mWh']],
                'wh' => ['watt-hour', 'symbols' => ['uk' => 'Вт·год', 'ru' => 'Вт·ч', 'en' => 'Wh']],
                'kwh' => ['kilowatt-hour'],
                'btu' => ['british-thermal-unit', 'also' => ['BTU', 'БТЕ', 'BTUs']],
            ],
        ],
        'data' => [
            'label' => 'Памʼять',
            'units' => [
                'bit' => ['bit'],
                'byte' => ['byte', 'also' => ['Б', 'байти', 'байтів', 'байта', 'байтов']],
                'kb' => ['kilobyte', 'also' => ['kB', 'KB', 'КБ', 'кБ', 'Кб']],
                'mb' => ['megabyte', 'names' => ['МБ', 'МБ', 'MB', 'MB'], 'also' => ['Мб']],
                'gb' => ['gigabyte', 'names' => ['ГБ', 'ГБ', 'GB', 'GB', 'гіг'], 'also' => ['гиг', 'Гб']],
                'tb' => ['terabyte', 'names' => ['ТБ', 'ТБ', 'TB', 'TB'], 'also' => ['Тб']],
                'mbit' => ['megabit', 'also' => ['Mbit', 'Мбіт', 'Мбит']],
                'gbit' => ['gigabit', 'also' => ['Gbit', 'Гбіт', 'Гбит']],
                'kib' => ['kibibyte', 'symbols' => ['uk' => 'КіБ', 'ru' => 'КиБ', 'en' => 'KiB']],
                'mib' => ['mebibyte', 'symbols' => ['uk' => 'МіБ', 'ru' => 'МиБ', 'en' => 'MiB']],
                'gib' => ['gibibyte', 'symbols' => ['uk' => 'ГіБ', 'ru' => 'ГиБ', 'en' => 'GiB']],
                'tib' => ['tebibyte', 'symbols' => ['uk' => 'ТіБ', 'ru' => 'ТиБ', 'en' => 'TiB']],
            ],
        ],
        'data_rate' => [
            'label' => 'Швидкість даних',
            'units' => [
                'mbit_s' => ['megabit-per-second', 'also' => ['Mbps', 'Mbit/s', 'Мбіт/с', 'Мбит/с']],
                'gbit_s' => ['gigabit-per-second', 'also' => ['Gbps', 'Gbit/s', 'Гбіт/с', 'Гбит/с']],
                'mb_s' => ['megabyte-per-second', 'also' => ['MBps', 'MB/s', 'МБ/с']],
                'gb_s' => ['gigabyte-per-second', 'also' => ['GB/s', 'ГБ/с']],
                'mib_s' => ['mebibyte-per-second', 'symbols' => ['uk' => 'МіБ/с', 'ru' => 'МиБ/с', 'en' => 'MiB/s']],
                'gib_s' => ['gibibyte-per-second', 'symbols' => ['uk' => 'ГіБ/с', 'ru' => 'ГиБ/с', 'en' => 'GiB/s']],
            ],
        ],
        'operations' => [
            'label' => 'Операції за секунду',
            'units' => [
                'iops' => [null, 'factor' => 1.0, 'symbols' => ['en' => 'IOPS']],
            ],
        ],
        'frequency' => [
            'label' => 'Частота',
            'units' => [
                'hz' => ['hertz'],
                'khz' => ['kilohertz'],
                'mhz' => ['megahertz'],
                'ghz' => ['gigahertz'],
            ],
        ],
        'rotation' => [
            'label' => 'Оберти',
            'units' => [
                'rpm' => ['revolution-per-minute', 'also' => ['rpm', 'об/хв', 'об/мин', 'об.хв', 'U/min', 'r/min', 'obr/min']],
            ],
        ],
        'rate' => [
            'label' => 'Частота подій',
            'units' => [
                'fps' => [null, 'factor' => 60.0, 'symbols' => ['uk' => 'кадрів/с', 'ru' => 'кадров/с', 'en' => 'fps'], 'also' => ['кадр/с', 'к/с', 'fps']],
                'bpm' => [null, 'factor' => 1.0, 'symbols' => ['uk' => 'уд/хв', 'ru' => 'уд/мин', 'en' => 'bpm']],
                'page_min' => [null, 'factor' => 1.0, 'symbols' => ['uk' => 'стор/хв', 'ru' => 'стр/мин', 'en' => 'pages/min'], 'also' => ['арк/хв', 'лист/мин']],
            ],
        ],
        'speed' => [
            'label' => 'Швидкість',
            'units' => [
                'm_s' => ['meter-per-second'],
                'km_h' => ['kilometer-per-hour', 'also' => ['kmh', 'kph', 'km/hr']],
                'mph' => ['mile-per-hour', 'also' => ['mph', 'mi/h', 'миль/ч', 'миль/год']],
                'knot' => ['knot'],
            ],
        ],
        'flow' => [
            'label' => 'Витрата і продуктивність',
            'units' => [
                'l_min' => ['liter-per-minute', 'symbols' => ['uk' => 'л/хв', 'ru' => 'л/мин', 'en' => 'l/min'], 'also' => ['lpm']],
                'l_h' => ['liter-per-hour', 'symbols' => ['uk' => 'л/год', 'ru' => 'л/ч', 'en' => 'l/h'], 'also' => ['l/hr']],
                'm3_h' => ['cubic-meter-per-hour', 'symbols' => ['uk' => 'м³/год', 'ru' => 'м³/ч', 'en' => 'm³/h'], 'also' => ['куб.м/год', 'куб.м/ч', 'cbm/h']],
                'cfm' => ['cubic-foot-per-minute', 'symbols' => ['en' => 'CFM'], 'also' => ['cfm', 'ft³/min']],
            ],
        ],
        'pressure' => [
            'label' => 'Тиск',
            'units' => [
                'pa' => ['pascal', 'also' => ['Pa', 'Па', 'паскаль', 'паскалі']],
                'hpa' => ['hectopascal'],
                'kpa' => ['kilopascal', 'also' => ['kPa', 'кПа']],
                'mpa' => ['megapascal', 'also' => ['MPa', 'МПа']],
                'mbar' => ['millibar'],
                'bar' => ['bar', 'also' => ['bars', 'бари', 'барів']],
                'atm' => ['atmosphere', 'also' => ['атм', 'atm']],
                'psi' => ['pound-force-per-square-inch', 'also' => ['psi']],
                'mmhg' => ['millimeter-ofhg', 'also' => ['mmHg', 'мм рт. ст.', 'мм рт.ст.', 'мм рт ст']],
                'mm_h2o' => [null, 'factor' => 9.80665, 'like' => 'pascal', 'symbols' => ['uk' => 'мм вод. ст.', 'ru' => 'мм вод. ст.', 'en' => 'mm H₂O'], 'also' => ['мм в.с.', 'мм в. ст.', 'mmH2O', 'mm H2O', 'mm WS']],
            ],
        ],
        'force' => [
            'label' => 'Сила',
            'units' => [
                'n' => ['newton', 'also' => ['ньютон', 'ньютони', 'ньютонов', 'ньютонів']],
                'kn' => ['kilonewton', 'symbols' => ['uk' => 'кН', 'ru' => 'кН', 'en' => 'kN']],
                'kgf' => ['kilogram-force', 'factor' => 9.80665, 'like' => 'newton', 'symbols' => ['uk' => 'кгс', 'ru' => 'кгс', 'en' => 'kgf']],
                'lbf' => ['pound-force'],
            ],
        ],
        'torque' => [
            'label' => 'Крутний момент',
            'units' => [
                'nm' => ['newton-meter', 'also' => ['Нм', 'Nm']],
                'lbf_ft' => ['pound-force-foot', 'also' => ['ft-lb', 'lb-ft', 'ft-lbs']],
            ],
        ],
        'temperature' => [
            'label' => 'Температура',
            'units' => [
                'c' => ['celsius', 'also' => ['°C', 'C°', '°С', 'С°', 'град. C', 'градусов C', 'градусів C', 'цельсий', 'цельсій', 'град. С', 'градусов С', 'градусів С', 'C', 'С']],
                'f' => ['fahrenheit', 'also' => ['°F', 'F°', 'фаренгейт', 'F']],
            ],
        ],
        'color_temperature' => [
            'label' => 'Колірна температура',
            'units' => [
                'k' => ['kelvin', 'also' => ['K', 'К', 'кельвін', 'кельвин']],
            ],
        ],
        'angle' => [
            'label' => 'Кут',
            'units' => [
                'deg' => ['degree', 'also' => ['°', 'град', 'гр.', 'градус', 'градуси', 'degrees']],
                'rad' => ['radian'],
            ],
        ],
        'light' => [
            'label' => 'Світловий потік',
            'units' => ['lm' => ['lumen', 'also' => ['lumens', 'люменов', 'люмен', 'люмени']]],
        ],
        'illuminance' => [
            'label' => 'Освітленість',
            'units' => ['lx' => ['lux', 'also' => ['люкс', 'люкси', 'люксы']]],
        ],
        'luminous_intensity' => [
            'label' => 'Сила світла',
            'units' => ['cd' => ['candela', 'also' => ['кд', 'cd']]],
        ],
        'luminance' => [
            'label' => 'Яскравість',
            'units' => ['nit' => ['candela-per-square-meter', 'symbols' => ['uk' => 'кд/м²', 'ru' => 'кд/м²', 'en' => 'cd/m²'], 'also' => ['nit', 'nits', 'ніт', 'нит']]],
        ],
        'resistance' => [
            'label' => 'Опір',
            'units' => [
                'ohm' => ['ohm', 'also' => ['Ω', 'Ω', 'Ом', 'ohm', 'ohms']],
                'kohm' => ['kiloohm', 'symbols' => ['uk' => 'кОм', 'ru' => 'кОм', 'en' => 'kΩ']],
            ],
        ],
        'sound' => [
            'label' => 'Гучність',
            'units' => ['db' => [null, 'factor' => 1.0, 'symbols' => ['uk' => 'дБ', 'ru' => 'дБ', 'en' => 'dB'], 'also' => ['dBA', 'dB(A)', 'дБА', 'дБ(А)', 'децибел', 'децибелів', 'децибелов', 'decibel', 'decibels']]],
        ],
        'optics' => [
            'label' => 'Оптична сила',
            'units' => ['dpt' => [null, 'factor' => 1.0, 'symbols' => ['uk' => 'дптр', 'ru' => 'дптр', 'en' => 'dpt'], 'also' => ['діоптрій', 'диоптрий', 'dioptre', 'diopter', 'D']]],
        ],
        'picture' => [
            'label' => 'Зображення',
            'units' => [
                'px' => ['pixel', 'also' => ['px', 'пікс', 'пикс', 'пікселів', 'пикселей', 'pixels']],
                'mp' => ['megapixel', 'also' => ['MP', 'МП', 'Мп', 'мегапиксель', 'мегапікселів', 'мегапікселя', 'mpix', 'Мпікс', 'Мпикс']],
            ],
        ],
        'print' => [
            'label' => 'Щільність точок',
            'units' => ['dpi' => ['dot-per-inch', 'symbols' => ['en' => 'dpi'], 'also' => ['dpi', 'ppi', 'точок/дюйм', 'точек/дюйм']]],
        ],
    ],
];
