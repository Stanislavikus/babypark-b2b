<?php

namespace Tests\Feature\Localization\MysqlJsonOrder;

use Tests\Concerns\EmulatesMysqlJsonNormalization;
use Tests\Feature\Localization\ProductLocalizedValueWriterTest;

/**
 * Every test of ProductLocalizedValueWriterTest, run against a database that hands JSON objects back the way MySQL does
 * (re-ordered keys, normalised spacing): see EmulatesMysqlJsonNormalization.
 */
final class ProductLocalizedValueWriterUnderMysqlJsonOrderTest extends ProductLocalizedValueWriterTest
{
    use EmulatesMysqlJsonNormalization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emulateMysqlJsonNormalization();
    }
}
