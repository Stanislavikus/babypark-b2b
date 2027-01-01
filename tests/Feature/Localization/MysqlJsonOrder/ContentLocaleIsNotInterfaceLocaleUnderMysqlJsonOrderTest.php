<?php

namespace Tests\Feature\Localization\MysqlJsonOrder;

use Tests\Concerns\EmulatesMysqlJsonNormalization;
use Tests\Feature\Localization\ContentLocaleIsNotInterfaceLocaleTest;

/**
 * Every test of ContentLocaleIsNotInterfaceLocaleTest, run against a database that hands JSON objects back the way MySQL does
 * (re-ordered keys, normalised spacing): see EmulatesMysqlJsonNormalization.
 */
final class ContentLocaleIsNotInterfaceLocaleUnderMysqlJsonOrderTest extends ContentLocaleIsNotInterfaceLocaleTest
{
    use EmulatesMysqlJsonNormalization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emulateMysqlJsonNormalization();
    }
}
