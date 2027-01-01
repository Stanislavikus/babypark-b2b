<?php

namespace Tests\Feature\Localization\MysqlJsonOrder;

use Tests\Concerns\EmulatesMysqlJsonNormalization;
use Tests\Feature\Localization\ProductTranslationsBackfillTest;

/**
 * Every test of ProductTranslationsBackfillTest, run against a database that hands JSON objects back the way MySQL does
 * (re-ordered keys, normalised spacing): see EmulatesMysqlJsonNormalization.
 */
final class ProductTranslationsBackfillUnderMysqlJsonOrderTest extends ProductTranslationsBackfillTest
{
    use EmulatesMysqlJsonNormalization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emulateMysqlJsonNormalization();
    }
}
