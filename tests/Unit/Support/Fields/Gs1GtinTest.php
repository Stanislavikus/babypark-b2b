<?php

namespace Tests\Unit\Support\Fields;

use App\Support\Fields\Gs1Gtin;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class Gs1GtinTest extends TestCase
{
    #[Test]
    public function accepts_valid_lengths_with_correct_check_digit(): void
    {
        foreach ([8, 12, 13, 14] as $length) {
            $gtin = Gs1Gtin::sample($length);
            $this->assertTrue(Gs1Gtin::isValid($gtin), "Expected valid GTIN length {$length}");
        }
    }

    #[Test]
    public function rejects_invalid_values(): void
    {
        $this->assertFalse(Gs1Gtin::isValid('12ab5678'));
        $this->assertFalse(Gs1Gtin::isValid('123456789'));
        $this->assertFalse(Gs1Gtin::isValid('123456789012345'));
        $this->assertFalse(Gs1Gtin::isValid('4006381333932'));
    }

    #[Test]
    public function empty_value_is_valid(): void
    {
        $this->assertTrue(Gs1Gtin::isValid(null));
        $this->assertTrue(Gs1Gtin::isValid(''));
    }
}
