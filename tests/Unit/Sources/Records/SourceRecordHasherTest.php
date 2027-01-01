<?php

namespace Tests\Unit\Sources\Records;

use App\Services\Sources\Records\SourceRecordHasher;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SourceRecordHasherTest extends TestCase
{
    private SourceRecordHasher $hasher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hasher = new SourceRecordHasher;
    }

    #[Test]
    public function key_order_does_not_change_hash(): void
    {
        $hashA = $this->hasher->hash(['b' => '2', 'a' => '1']);
        $hashB = $this->hasher->hash(['a' => '1', 'b' => '2']);

        $this->assertSame($hashA, $hashB);
    }

    #[Test]
    public function empty_string_equals_null(): void
    {
        $hashA = $this->hasher->hash(['sku' => '']);
        $hashB = $this->hasher->hash(['sku' => null]);

        $this->assertSame($hashA, $hashB);
    }

    #[Test]
    public function numeric_and_boolean_values_normalize_consistently(): void
    {
        $hashInt = $this->hasher->hash(['qty' => 1]);
        $hashFloat = $this->hasher->hash(['qty' => 1.0]);
        $hashString = $this->hasher->hash(['qty' => '1']);
        $hashBool = $this->hasher->hash(['flag' => true]);

        $this->assertSame($hashInt, $hashFloat);
        $this->assertSame($hashInt, $hashString);
        $this->assertSame($this->hasher->hash(['flag' => '1']), $hashBool);
        $this->assertSame($this->hasher->hash(['flag' => false]), $this->hasher->hash(['flag' => '0']));
    }

    #[Test]
    public function excluded_keys_do_not_affect_hash(): void
    {
        $base = $this->hasher->hash(['name' => 'Base', 'seo_title' => 'A'], ['seo_title']);
        $changed = $this->hasher->hash(['name' => 'Base', 'seo_title' => 'B'], ['seo_title']);

        $this->assertSame($base, $changed);
    }

    #[Test]
    public function meaningful_field_changes_hash(): void
    {
        $hashA = $this->hasher->hash(['name' => 'One']);
        $hashB = $this->hasher->hash(['name' => 'Two']);

        $this->assertNotSame($hashA, $hashB);
    }
}
