<?php

namespace Tests\Feature\Sources\Odoo;

use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OdooScheduleRegistrationTest extends TestCase
{
    #[Test]
    public function schedule_lists_odoo_commands(): void
    {
        Artisan::call('schedule:list');
        $output = Artisan::output();

        $this->assertStringContainsString('sources:odoo-read-due', $output);
        $this->assertStringContainsString('sources:odoo-reconcile-all', $output);
        $this->assertStringContainsString('connectors:dispatch-adobe-magento-structure-refresh', $output);
    }
}
