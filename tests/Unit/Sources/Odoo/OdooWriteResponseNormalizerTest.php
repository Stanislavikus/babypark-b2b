<?php

namespace Tests\Unit\Sources\Odoo;

use App\Services\Sources\Odoo\Write\OdooWriteNormalizedOutcome;
use App\Services\Sources\Odoo\Write\OdooWriteResponseNormalizer;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OdooWriteResponseNormalizerTest extends TestCase
{
    private OdooWriteResponseNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->normalizer = new OdooWriteResponseNormalizer;
    }

    #[Test]
    public function normalizes_result_object_form(): void
    {
        $result = $this->normalizer->normalize('bp_saas_set_name', [
            'result' => ['status' => 'applied'],
        ]);

        $this->assertSame(OdooWriteNormalizedOutcome::Applied, $result->outcome);
    }

    #[Test]
    public function normalizes_list_with_status_form(): void
    {
        $result = $this->normalizer->normalize('bp_saas_set_status', [
            ['status' => 'proposed', 'reason' => 'locked'],
        ]);

        $this->assertSame(OdooWriteNormalizedOutcome::Proposed, $result->outcome);
        $this->assertSame('locked', $result->reason);
    }

    #[Test]
    public function unknown_shape_is_failed_protocol(): void
    {
        $result = $this->normalizer->normalize('bp_saas_set_name', ['unexpected' => true]);

        $this->assertSame(OdooWriteNormalizedOutcome::FailedProtocol, $result->outcome);
    }

    #[Test]
    public function empty_list_is_unchanged_for_probe(): void
    {
        $result = $this->normalizer->normalize('bp_saas_set_name', []);

        $this->assertSame(OdooWriteNormalizedOutcome::Unchanged, $result->outcome);
    }
}
